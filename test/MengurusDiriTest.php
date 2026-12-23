<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Dashboard\Pengaturan;
use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\Pemasang;
use AdeMS\Dapur\Organisasi\ConfigProvider;
use AdeMS\Dapur\Organisasi\DaftarIzin;
use AdeMS\Dapur\Organisasi\Handler\AksesHandler;
use AdeMS\Dapur\Organisasi\Handler\HandlerOrganisasi;
use AdeMS\Dapur\Organisasi\Handler\LogoHandler;
use AdeMS\Dapur\Organisasi\Handler\OrganisasiDetailHandler;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\KepalaMenuOrganisasi;
use AdeMS\Dapur\Organisasi\LogoOrganisasi;
use AdeMS\Dapur\Organisasi\NamaTabel;
use AdeMS\Dapur\Organisasi\Notifikasi\SumberOrganisasi;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\OrganisasiSkema;
use AdeMS\Dapur\Organisasi\Wewenang;
use AdeMS\Dapur\User\BatasanDomain;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\TokenCsrf;
use AdeMS\Dapur\User\User;
use DateTimeImmutable;
use DateTimeZone;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Organisasi mengurus diri (1.4): izin 'organisasi.*' dan pengamannya, keluar sendiri, kabar ke Admin Organisasi, logo,
 * dan organisasi di menu samping. Handlernya dijalankan sungguhan; yang dipalsukan hanya penyaji halaman.
 *
 * Akun: 1 = Admin Organisasi, 2 = Staff Administrasi, 3 = anggota biasa, 4 = admin website (bukan anggota).
 */
final class MengurusDiriTest extends Basis
{
    private Organisasi $o;
    private SesiUji $sesi;
    /** @var array<string, mixed> data halaman terakhir */
    private array $data = [];
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir() . '/org-logo-' . bin2hex(random_bytes(6));
        $this->sesi   = new SesiUji();
        foreach ([1 => DaftarUser::PERAN_ANGGOTA, 2 => DaftarUser::PERAN_ANGGOTA, 3 => DaftarUser::PERAN_ANGGOTA, 4 => DaftarUser::PERAN_ADMIN_WEB] as $id => $peran) {
            $this->user->tambahAkses($id, self::LINGKUP, $peran);
        }
        $this->o = $this->kelola->buat(self::LINGKUP, 'PT Contoh Jaringan', '', '', 1, 1);
        $this->kelola->tambahAnggota($this->o, 2, K::PERAN_ANGGOTA, 1, '', null, [Wewenang::STAFF, 'kabel.pemantau']);
        $this->kelola->tambahAnggota($this->o, 3, K::PERAN_ANGGOTA, 1);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->folder . '/*') ?: []);
        @rmdir($this->folder);
    }

    /** Izin contoh dari Basis ditambah izin milik modul ini sendiri. */
    protected function susun(?BatasanDomain $domain = null): void
    {
        parent::susun($domain);
        $sendiri      = (new ConfigProvider())()['organisasi'];
        $this->kelola = new K($this->db, new NamaTabel('uji_'), new DaftarIzin([
            'izin'  => ['kabel.aset.lihat' => 'Melihat aset', 'kabel.aset.ajukan' => 'Mengajukan', 'kabel.aset.setujui' => 'Menyetujui'] + $sendiri['izin'],
            'peran' => [
                'kabel.teknisi'  => ['label' => 'Teknisi', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat', 'kabel.aset.ajukan']],
                'kabel.pemantau' => ['label' => 'Pemantau', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat']],
            ] + $sendiri['peran'],
        ]), new DateTimeZone('Asia/Jakarta'), fn (): DateTimeImmutable => $this->kini);
        $this->izin     = new \AdeMS\Dapur\Organisasi\Izin($this->kelola);
        $this->undangan = new KelolaUndangan($this->db, new NamaTabel('uji_'), $this->kelola, $this->user, null, $domain ?? new BatasanDomain());
    }

    private function penyaji(): PenyajiHalaman
    {
        return new class (function (string $t, array $d): void {
            $this->data = ['template' => $t] + $d;
        }) implements PenyajiHalaman {
            public function __construct(private readonly \Closure $simpan)
            {
            }

            public function halaman(string $template, ServerRequestInterface $request, array $data = [], int $status = 200): ResponseInterface
            {
                ($this->simpan)($template, $data);

                return new EmptyResponse($status);
            }
        };
    }

    /** @param class-string<HandlerOrganisasi> $kelas */
    private function handler(string $kelas, array $lagi = []): HandlerOrganisasi
    {
        // Izin menyimpan hasil per permintaan.
        $izin = new \AdeMS\Dapur\Organisasi\Izin($this->kelola);

        return new $kelas($this->kelola, $izin, new OrganisasiAktif($this->kelola), $this->penyaji(), self::LINGKUP, '/organisasi', new DateTimeZone('Asia/Jakarta'), $this->user, $this->undangan, ...$lagi);
    }

    private function permintaan(int $userId, string $metode = 'GET'): ServerRequest
    {
        return (new ServerRequest([], [], 'https://kabel.test/organisasi/' . $this->o->kode, $metode))
            ->withAttribute('kode', $this->o->kode)
            ->withAttribute(User::class, $this->user->cariId($userId))
            ->withAttribute(Sesi::class, $this->sesi)
            ->withAttribute(WajibMasukMiddleware::ATRIBUT_PERAN, $userId === 4 ? DaftarUser::PERAN_ADMIN_WEB : DaftarUser::PERAN_ANGGOTA);
    }

    /**
     * Mengirim satu aksi; mengembalikan kode status dan galat yang ditampilkan ('' bila berhasil).
     *
     * @param array<string, mixed> $isi
     * @return array{0: int, 1: string}
     */
    private function kirim(int $userId, array $isi, array $file = []): array
    {
        $this->data = [];
        $this->sesi->hapus(HandlerOrganisasi::SESI_GALAT);
        $h = $this->handler(OrganisasiDetailHandler::class, ['logo' => new LogoOrganisasi($this->folder)]);
        $r = $h->handle($this->permintaan($userId, 'POST')
            ->withParsedBody($isi + [TokenCsrf::FIELD => (new TokenCsrf($this->sesi))->token()])
            ->withUploadedFiles($file));

        return [$r->getStatusCode(), (string) ($this->sesi->ambil(HandlerOrganisasi::SESI_GALAT) ?? $this->data['galat'] ?? '')];
    }

    private function kode(int $userId): string
    {
        return (string) $this->user->cariId($userId)?->kode;
    }

    /** @return list<string> */
    private function peran(int $userId): array
    {
        $p = array_keys($this->kelola->keanggotaan($this->o->id, $userId)['peran_rinci'] ?? []);
        sort($p);

        return $p;
    }

    public function testStaffTidakBisaMenaikkanHak(): void
    {
        $awal = $this->peran(2);

        // Peran dasar: hanya Admin Organisasi.
        self::assertSame(403, $this->kirim(2, ['aksi' => 'peran', 'user' => $this->kode(2), 'peran' => 'admin'])[0]);
        self::assertSame(403, $this->kirim(2, ['aksi' => 'peran', 'user' => $this->kode(3), 'peran' => 'admin'])[0]);
        // Data organisasi dan logo butuh izin sendiri; menonaktifkan organisasi hanya admin website.
        foreach (['ubah', 'logo', 'logo_hapus', 'aktif'] as $aksi) {
            self::assertSame(403, $this->kirim(2, ['aksi' => $aksi, 'nama' => 'PT Lain'])[0], $aksi);
        }

        // Dirinya sendiri dan Admin Organisasi tidak bisa disentuh.
        foreach ([2 => 'Anda sendiri', 1 => 'Admin Organisasi lain'] as $id => $bunyi) {
            foreach (['peran_modul' => ['peran_modul' => []], 'masa' => ['berakhir' => ''], 'tangguhkan' => [], 'lanjutkan' => [], 'keluarkan' => []] as $aksi => $isi) {
                self::assertStringContainsString($bunyi, $this->kirim(2, ['aksi' => $aksi, 'user' => $this->kode($id)] + $isi)[1], "{$aksi} akun {$id}");
            }
        }
        self::assertSame($awal, $this->peran(2));

        // Peran dengan izin yang tidak ia miliki ditolak; yang semua izinnya ia punya boleh.
        self::assertStringContainsString('tidak Anda miliki', $this->kirim(2, ['aksi' => 'peran_modul', 'user' => $this->kode(3), 'peran_modul' => ['kabel.teknisi']])[1]);
        self::assertSame([], $this->peran(3));
        self::assertSame('', $this->kirim(2, ['aksi' => 'peran_modul', 'user' => $this->kode(3), 'peran_modul' => ['kabel.pemantau']])[1]);
        self::assertSame(['kabel.pemantau'], $this->peran(3));
    }

    public function testStaffTidakBisaMenaikkanHakLewatUndangan(): void
    {
        [$status, $galat] = $this->kirim(2, ['aksi' => 'undang', 'email' => 'd@contoh.test', 'peran' => 'admin']);
        self::assertSame(422, $status);
        self::assertStringContainsString('mengangkat Admin Organisasi', $galat);
        self::assertStringContainsString('tidak Anda miliki', $this->kirim(2, ['aksi' => 'undang', 'email' => 'd@contoh.test', 'peran' => 'anggota', 'peran_modul' => ['kabel.teknisi']])[1]);
        self::assertSame([], $this->undangan->untukOrganisasi($this->o->id));

        self::assertSame('', $this->kirim(2, ['aksi' => 'undang', 'email' => 'd@contoh.test', 'peran' => 'anggota', 'peran_modul' => ['kabel.pemantau']])[1]);
        self::assertCount(1, $this->undangan->untukOrganisasi($this->o->id));
        self::assertNotSame('', $this->kirim(2, ['aksi' => 'undang', 'email' => 'b@contoh.test', 'peran' => 'anggota'])[1], 'mengundang diri sendiri');

        // Undangan buatan admin yang menawarkan lebih banyak: tidak bisa diurus staff.
        $kode = $this->undangan->untukOrganisasi($this->o->id)[0]['kode'];
        self::assertSame('', $this->kirim(2, ['aksi' => 'undangan_batal', 'undangan' => $kode])[1]);
        $tinggi = $this->undangan->undang($this->o, $this->user->cariId(4), 'd@contoh.test', K::PERAN_ANGGOTA, ['kabel.teknisi'], null, 1)['kode'];
        self::assertStringContainsString('hanya bisa diurus Admin Organisasi', $this->kirim(2, ['aksi' => 'undangan_batal', 'undangan' => $tinggi])[1]);
        self::assertStringContainsString('hanya bisa diurus Admin Organisasi', $this->kirim(2, ['aksi' => 'undangan_ulang', 'undangan' => $tinggi])[1]);
        self::assertSame(KelolaUndangan::MENUNGGU, $this->undangan->untukOrganisasi($this->o->id)[0]['status']);
    }

    public function testPeranDiLuarWewenangDibiarkan(): void
    {
        $this->kelola->aturPeranModul($this->o, 3, ['kabel.teknisi', 'kabel.pemantau'], 1, '', ['kabel.teknisi' => '2026-12-20']);
        // Formulir staff tidak mengirim peran yang terkunci. Termasuk sesudah tanggalnya lewat.
        self::assertSame('', $this->kirim(2, ['aksi' => 'peran_modul', 'user' => $this->kode(3), 'peran_modul' => [Wewenang::STAFF]])[1]);
        self::assertSame(['kabel.teknisi', Wewenang::STAFF], $this->peran(3));
        $this->jam('2026-12-25 03:00:00');
        self::assertSame('', $this->kirim(2, ['aksi' => 'peran_modul', 'user' => $this->kode(3), 'peran_modul' => []])[1]);
        $rinci = $this->kelola->keanggotaan($this->o->id, 3)['peran_rinci'];
        self::assertSame(['kabel.teknisi'], array_keys($rinci));
        self::assertSame('2026-12-20', $rinci['kabel.teknisi']['berakhir']);
    }

    public function testStaffMengurusAnggotaDanYangTampil(): void
    {
        $this->handler(OrganisasiDetailHandler::class)->handle($this->permintaan(2));
        self::assertSame([false, false, true, true], [$this->data['bolehPenuh'], $this->data['bolehData'], $this->data['bolehAnggota'], $this->data['bolehRiwayat']]);
        self::assertSame(['kabel.teknisi'], $this->data['peranTerkunci']);
        self::assertSame(['Nama A' => false, 'Nama B' => false, 'Nama C' => true], array_column($this->data['anggota'], 'bisaDiatur', 'nama'));
        self::assertSame([['nama' => 'Nama D', 'label' => DaftarUser::label(DaftarUser::PERAN_ADMIN_WEB)]], $this->data['pengelolaWebsite']);
        self::assertNotSame([], $this->data['riwayat']);
        self::assertSame(200, $this->handler(AksesHandler::class)->handle($this->permintaan(2))->getStatusCode());

        self::assertSame('', $this->kirim(2, ['aksi' => 'tangguhkan', 'user' => $this->kode(3), 'alasan' => 'cuti'])[1]);
        self::assertSame('', $this->kirim(2, ['aksi' => 'lanjutkan', 'user' => $this->kode(3)])[1]);
        self::assertSame('', $this->kirim(2, ['aksi' => 'masa', 'user' => $this->kode(3), 'berakhir' => '2027-01-31'])[1]);
        self::assertSame('', $this->kirim(2, ['aksi' => 'keluarkan', 'user' => $this->kode(3)])[1]);
        self::assertFalse($this->kelola->keanggotaan($this->o->id, 3)['aktif'] ?? false);

        // Haknya hilang begitu perannya dicabut.
        $this->kelola->aturPeranModul($this->o, 2, [], 1);
        self::assertSame(403, $this->kirim(2, ['aksi' => 'undang', 'email' => 'd@contoh.test', 'peran' => 'anggota'])[0]);
    }

    /** Batasan dari modul (BatasanAnggota) tampil per anggota di "Siapa boleh apa"; Admin Organisasi tidak dibatasi. */
    public function testBatasanModulDiSiapaBolehApa(): void
    {
        $sumber = static fn (array $isi): \Closure => static fn (): \AdeMS\Dapur\Organisasi\BatasanAnggota => new class ($isi) implements \AdeMS\Dapur\Organisasi\BatasanAnggota {
            public function __construct(private readonly array $isi)
            {
            }

            public function untukOrganisasi(\AdeMS\Dapur\Organisasi\Organisasi $organisasi): array
            {
                return $this->isi;
            }
        };
        $gagal = static fn (): \AdeMS\Dapur\Organisasi\BatasanAnggota => throw new \RuntimeException('tabel belum ada');
        $h     = $this->handler(AksesHandler::class, ['batasan' => [
            'kabel' => ['label' => 'Kabel', 'sumber' => $sumber([1 => 'Hanya region Utara', 3 => 'Hanya aset di region Bandung', 99 => 'bukan anggota', 2 => '  '])],
            'rusak' => ['label' => 'Rusak', 'sumber' => $gagal],
            'uang'  => ['label' => 'Uang', 'sumber' => $sumber([3 => 'Hanya buku Kas Kecil'])],
        ]]);
        self::assertSame(200, $h->handle($this->permintaan(1))->getStatusCode(), 'modul yang gagal dibaca tidak menjatuhkan halaman');
        $per = array_column($this->data['susunan'], 'batasan', 'user_id');
        self::assertSame([], $per[1], 'Admin Organisasi tidak dibatasi walau modul menyebutnya');
        self::assertSame([], $per[2], 'keterangan kosong diabaikan');
        self::assertSame([['modul' => 'Kabel', 'teks' => 'Hanya aset di region Bandung'], ['modul' => 'Uang', 'teks' => 'Hanya buku Kas Kecil']], $per[3]);

        // Tanpa modul yang mendaftar, kuncinya tetap ada dan kosong.
        $this->handler(AksesHandler::class)->handle($this->permintaan(1));
        self::assertSame([[], [], []], array_column($this->data['susunan'], 'batasan'));
    }

    public function testAnggotaBiasaHanyaMelihatDanBisaKeluar(): void
    {
        $this->handler(OrganisasiDetailHandler::class)->handle($this->permintaan(3));
        self::assertSame([false, false, false, false], [$this->data['bolehPenuh'], $this->data['bolehData'], $this->data['bolehAnggota'], $this->data['bolehRiwayat']]);
        self::assertSame([[], [], []], [$this->data['undangan'], $this->data['riwayat'], $this->data['pengelolaWebsite']]);
        self::assertTrue($this->data['anggotaSaya']);
        self::assertSame(403, $this->handler(AksesHandler::class)->handle($this->permintaan(3))->getStatusCode());
        foreach (['undang', 'peran_modul', 'keluarkan', 'ubah', 'peran', 'entah'] as $aksi) {
            self::assertSame(403, $this->kirim(3, ['aksi' => $aksi, 'user' => $this->kode(2)])[0], $aksi);
        }

        self::assertSame([302, ''], $this->kirim(3, ['aksi' => 'keluar']));
        self::assertFalse($this->kelola->keanggotaan($this->o->id, 3)['aktif'] ?? false);
        self::assertContains(K::KELUAR_SENDIRI, $this->peristiwa($this->o->id));
        self::assertSame(404, $this->kirim(3, ['aksi' => 'keluar'])[0], 'sudah bukan anggota');
    }

    public function testAdminTerakhirTidakBisaKeluar(): void
    {
        $this->handler(OrganisasiDetailHandler::class)->handle($this->permintaan(1));
        self::assertTrue($this->data['adminTerakhir']);
        self::assertStringContainsString('belum bisa keluar', $this->kirim(1, ['aksi' => 'keluar'])[1]);
        $this->kelola->ubahPeran($this->o, 2, K::PERAN_ADMIN, 1);
        self::assertSame('', $this->kirim(1, ['aksi' => 'keluar'])[1]);
        self::assertSame(1, $this->kelola->jumlahAdmin($this->o->id));
    }

    /** @return list<string> judul kabar peristiwa di lonceng user */
    private function kabar(int $userId): array
    {
        $n = (new SumberOrganisasi($this->kelola, $this->undangan, self::LINGKUP, '/organisasi', new DateTimeZone('Asia/Jakarta')))
            ->daftar((new ServerRequest())->withAttribute(User::class, $this->user->cariId($userId)), 200);

        return array_values(array_map(static fn ($x): string => $x->judul, array_filter($n, static fn ($x): bool => str_starts_with($x->kunci, 'peristiwa:'))));
    }

    public function testKabarKeAdminOrganisasi(): void
    {
        self::assertSame([], $this->kabar(1), 'membuat organisasi dan menambah anggota bukan kabar');
        // Admin website memasukkan dirinya, anggota keluar sendiri.
        self::assertSame('', $this->kirim(4, ['aksi' => 'undang', 'email' => 'd@contoh.test', 'peran' => 'admin'])[1]);
        self::assertContains(K::MASUK_SENDIRI, $this->peristiwa($this->o->id));
        $this->jam('+1 hour');
        $this->kirim(3, ['aksi' => 'keluar']);

        $k = $this->kabar(1);
        self::assertCount(2, $k);
        self::assertStringContainsString('Nama C', $k[0]);
        self::assertStringContainsString('Nama D', $k[1]);
        self::assertCount(1, $this->kabar(4), 'perbuatannya sendiri tidak dikabarkan');
        self::assertSame([], $this->kabar(2), 'hanya untuk Admin Organisasi');
        $this->jam('+8 days');
        self::assertSame([], $this->kabar(1));
    }

    private function gambar(int $l, int $t): UploadedFile
    {
        $f = tempnam(sys_get_temp_dir(), 'uji');
        $g = imagecreatetruecolor($l, $t);
        imagepng($g, $f);

        return new UploadedFile($f, (int) filesize($f), UPLOAD_ERR_OK, 'logo.png', 'image/png');
    }

    public function testLogo(): void
    {
        self::assertSame('', $this->kirim(1, ['aksi' => 'logo'], ['logo' => $this->gambar(1000, 500)])[1]);
        $satu = (string) $this->kelola->cariId($this->o->id)?->logo;
        self::assertTrue(LogoOrganisasi::kodeSah($satu));
        self::assertSame([512, 256], array_slice((array) getimagesize("{$this->folder}/{$satu}.webp"), 0, 2));

        $logo = new LogoOrganisasi($this->folder);
        $buka = fn (string $lingkup, string $kode): int => (new LogoHandler($this->kelola, $logo, $lingkup))->handle((new ServerRequest())->withAttribute('kode', $kode))->getStatusCode();
        self::assertSame(200, $buka(self::LINGKUP, $satu));
        self::assertSame(404, $buka('uang.test', $satu), 'organisasi website lain');
        self::assertSame(404, $buka(self::LINGKUP, str_repeat('a', 32)));

        // Diganti: file lama terhapus. Bukan gambar: ditolak, logo tetap.
        self::assertSame('', $this->kirim(1, ['aksi' => 'logo'], ['logo' => $this->gambar(40, 40)])[1]);
        $dua = (string) $this->kelola->cariId($this->o->id)?->logo;
        self::assertFileDoesNotExist("{$this->folder}/{$satu}.webp");
        $f = tempnam(sys_get_temp_dir(), 'uji');
        file_put_contents($f, '<?php echo 1;');
        self::assertNotSame('', $this->kirim(1, ['aksi' => 'logo'], ['logo' => new UploadedFile($f, 13, UPLOAD_ERR_OK, 'logo.png', 'image/png')])[1]);
        self::assertSame($dua, $this->kelola->cariId($this->o->id)?->logo);

        self::assertSame('', $this->kirim(1, ['aksi' => 'logo_hapus'])[1]);
        self::assertNull($this->kelola->cariId($this->o->id)?->logo);
        self::assertSame([], glob($this->folder . '/*'));
    }

    public function testTanpaKolomLogoTetapJalan(): void
    {
        $this->db->query('ALTER TABLE uji_organisasi DROP COLUMN logo', 'execute');
        $this->susun();
        self::assertFalse($this->kelola->logoTersedia());
        self::assertNull($this->kelola->cariId($this->o->id)?->logo);
        $this->handler(OrganisasiDetailHandler::class, ['logo' => new LogoOrganisasi($this->folder)])->handle($this->permintaan(1));
        self::assertFalse($this->data['logoSiap']);
        self::assertSame(K::PESAN_LOGO_PASANG, $this->kirim(1, ['aksi' => 'logo'], ['logo' => $this->gambar(10, 10)])[1]);

        $p = new Pemasang(new KonteksSkema($this->db, 'uji_'), [new \AdeMS\Dapur\User\UserSkema(), new OrganisasiSkema()]);
        $p->jalankan($p->rencana());
        $this->susun();
        self::assertTrue($this->kelola->logoTersedia());
    }

    public function testKepalaMenu(): void
    {
        $kepala = new KepalaMenuOrganisasi($this->kelola, new OrganisasiAktif($this->kelola), new Pengaturan(['alamat_dasar' => '/']), self::LINGKUP, '/organisasi');
        self::assertNull($kepala->kepala(new ServerRequest()));
        self::assertNull($kepala->kepala($this->permintaan(4)), 'belum punya organisasi');
        $d = $kepala->kepala($this->permintaan(1))['data'];
        self::assertSame([$this->o->kode, [], '/'], [$d['aktif']->kode, $d['lain'], $d['kembali']]);

        $lain = $this->kelola->buat(self::LINGKUP, 'PT Aman', '', '', 1, 1);
        $d    = $kepala->kepala($this->permintaan(1))['data'];
        self::assertSame($lain->kode, $d['aktif']->kode, 'bawaan: urutan nama');
        self::assertSame([$this->o->kode], array_map(static fn (Organisasi $x): string => $x->kode, $d['lain']));
    }

    public function testHurufLogo(): void
    {
        $huruf = static fn (string $nama, ?string $pendek, ?string $inisial): string => (new Organisasi(1, '', '', $nama, $pendek, true, '', $inisial))->hurufLogo();
        self::assertSame('CJN', $huruf('PT. Contoh Jaringan Nusantara Raya', null, null));
        self::assertSame('C', $huruf('PT Contoh Jaringan', 'Contoh', null));
        self::assertSame('CJN', $huruf('PT Contoh', null, 'c.j-n1'));
        self::assertSame('', $huruf('...', null, null));
    }
}
