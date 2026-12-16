<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Organisasi\CakupanHubungan;
use AdeMS\Dapur\Organisasi\ConfigProvider;
use AdeMS\Dapur\Organisasi\DaftarHubungan;
use AdeMS\Dapur\Organisasi\DaftarIzin;
use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\Handler\HandlerOrganisasi;
use AdeMS\Dapur\Organisasi\Handler\HubunganHandler;
use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaHubungan as H;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\NamaTabel;
use AdeMS\Dapur\Organisasi\Notifikasi\SumberOrganisasi;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\PemindahOrganisasi;
use AdeMS\Dapur\Organisasi\Wewenang;
use AdeMS\Dapur\User\BatasanDomain;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\GabungAkun;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\NamaTabel as NamaTabelUser;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\TokenCsrf;
use AdeMS\Dapur\User\User;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Laminas\Db\Adapter\Adapter;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Hubungan antar organisasi (1.5): menawarkan, menjawab, memilih pemakai, dan siapa yang sungguh boleh memakainya.
 *
 * Akun: 1 = Admin Organisasi pemberi, 2 = Admin Organisasi penerima, 3 = anggota penerima, 4 = admin website.
 */
final class HubunganTest extends Basis
{
    private H $h;
    private CakupanUji $cakupan;
    private Organisasi $pemilik;
    private Organisasi $vendor;
    private SesiUji $sesi;
    /** @var array<string, mixed> */
    private array $data = [];
    private string $templat = '';

    protected function setUp(): void
    {
        $this->cakupan = new CakupanUji();
        $this->sesi    = new SesiUji();
        parent::setUp();
        foreach ([1, 2, 3] as $id) {
            $this->user->tambahAkses($id, self::LINGKUP, DaftarUser::PERAN_ANGGOTA);
        }
        $this->user->tambahAkses(4, self::LINGKUP, DaftarUser::PERAN_ADMIN_WEB);
        $this->pemilik = $this->kelola->buat(self::LINGKUP, 'PT Pemilik', '', 'PMK', 1, null);
        $this->vendor  = $this->kelola->buat(self::LINGKUP, 'CV Vendor', '', 'VDR', 2, null);
        $this->kelola->tambahAnggota($this->vendor, 3, K::PERAN_ANGGOTA, 2, '', null, ['kabel.pemantau']);
    }

    protected function susun(?BatasanDomain $domain = null): void
    {
        parent::susun($domain);
        $sendiri      = (new ConfigProvider())()['organisasi'];
        $this->kelola = new K($this->db, new NamaTabel('uji_'), new DaftarIzin([
            'izin'  => ['kabel.aset.lihat' => 'Melihat aset', 'kabel.aset.ubah' => 'Mengubah aset'] + $sendiri['izin'],
            'peran' => [
                'kabel.pemantau' => ['label' => 'Pemantau', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat']],
                'kabel.humas'    => ['label' => 'Humas', 'modul' => 'Kabel', 'izin' => [Wewenang::HUBUNGAN_KELOLA]],
            ] + $sendiri['peran'],
        ]), new DateTimeZone('Asia/Jakarta'), fn (): DateTimeImmutable => $this->kini);
        $this->undangan = new KelolaUndangan($this->db, new NamaTabel('uji_'), $this->kelola, $this->user);
        $this->segar();
    }

    /** Layanan yang menyimpan hasil per permintaan dibuat ulang, seperti permintaan halaman berikutnya. */
    private function segar(): void
    {
        $this->izin = new Izin($this->kelola);
        $this->h    = new H($this->db, new NamaTabel('uji_'), $this->kelola, $this->izin, new DaftarHubungan(self::pendaftaran()), fn (string $modul): CakupanHubungan => $this->cakupan);
    }

    protected function jam(string $ke): void
    {
        parent::jam($ke);
        $this->segar();
    }

    /** @return array<string, mixed> */
    private static function pendaftaran(): array
    {
        return ['kabel' => [
            'label' => 'Kabel', 'izin' => 'kabel.aset.lihat', 'cakupan' => CakupanUji::class,
            'tingkat' => ['rinci' => ['label' => 'Rinci', 'keterangan' => 'Semua data'], 'umum' => ['label' => 'Umum', 'keterangan' => 'Letak saja']],
            'jenis' => [
                'vendor'    => ['label' => 'Vendor', 'ikon' => 'tools', 'tingkat' => ['rinci', 'umum']],
                'regulator' => ['label' => 'Regulator', 'ikon' => 'bank', 'tingkat' => ['umum']],
            ],
        ]];
    }

    private function beri(?string $berakhir = '2027-01-31', string $jenis = 'vendor', string $tingkat = 'rinci'): string
    {
        return $this->h->beri($this->pemilik, $this->vendor, 'kabel', $jenis, $tingkat, ['kata' => ['tiang']], $berakhir, 'Kontrak 7', 1)['kode'];
    }

    private function aktif(?string $berakhir = '2027-01-31'): string
    {
        $kode = $this->beri($berakhir);
        $this->h->terima($this->vendor, $kode, 2);

        return $kode;
    }

    private function bisa(int $userId, ?Organisasi $sebagai = null): bool
    {
        $this->segar();

        return $this->h->dipakaiOleh($userId, $sebagai ?? $this->vendor, 'kabel') !== [];
    }

    private function tolakan(callable $kerja, string $potongan): void
    {
        try {
            $kerja();
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString($potongan, $e->getMessage());

            return;
        }
        self::fail('Seharusnya ditolak: ' . $potongan);
    }

    // ---------------------------------------------------------------- aturan

    public function testBaruTerbukaSesudahDiterimaDanHanyaBagiYangBerhak(): void
    {
        $kode = $this->beri();
        self::assertFalse($this->bisa(2), 'belum diterima');
        $this->h->terima($this->vendor, $kode, 2);

        self::assertTrue($this->bisa(2), 'Admin Organisasi penerima');
        self::assertFalse($this->bisa(3), 'anggota yang belum dipilih');
        self::assertFalse($this->bisa(1), 'pemberi bukan anggota penerima');
        self::assertFalse($this->bisa(4), 'admin website bukan anggota');
        self::assertFalse($this->bisa(1, $this->pemilik), 'satu arah: pemberi tidak mendapat apa pun');

        $this->h->aturPemakai($this->vendor, $kode, [3], 2);
        self::assertTrue($this->bisa(3));
        $x = $this->h->dipakaiOleh(3, $this->vendor, 'kabel')[0];
        self::assertSame($this->pemilik->id, $x['pemberi']->id);
        self::assertSame('rinci', $x['tingkat']);
        self::assertSame([], $this->h->dipakaiOleh(3, $this->vendor, 'uang'), 'modul lain');

        // Tanpa izin melihat di organisasinya sendiri, pilihan itu tidak memberi apa pun.
        $this->kelola->aturPeranModul($this->vendor, 3, ['kabel.humas'], 2);
        self::assertFalse($this->bisa(3));
        $this->kelola->aturPeranModul($this->vendor, 3, ['kabel.pemantau'], 2);
        $this->kelola->tangguhkan($this->vendor, 3, '', 2);
        self::assertFalse($this->bisa(3), 'keanggotaan ditangguhkan');
        $this->kelola->lanjutkan($this->vendor, 3, 2);
        self::assertTrue($this->bisa(3));

        // Dikeluarkan lalu kembali: tidak otomatis menjadi pemakai lagi.
        $this->kelola->keluarkan($this->vendor, 3, 2);
        self::assertFalse($this->bisa(3));
        $this->kelola->tambahAnggota($this->vendor, 3, K::PERAN_ANGGOTA, 2, '', null, ['kabel.pemantau']);
        self::assertFalse($this->bisa(3));
        $this->tolakan(fn () => $this->h->aturPemakai($this->vendor, $kode, [1], 2), 'bukan anggota');
    }

    public function testTangguhCabutBerakhirDanNonaktifLangsungMenutup(): void
    {
        $kode = $this->aktif();
        $this->h->tangguhkan($this->pemilik, $kode, 1);
        self::assertFalse($this->bisa(2));
        $this->h->lanjutkan($this->pemilik, $kode, 1);
        self::assertTrue($this->bisa(2));

        $this->kelola->aturAktif($this->pemilik, false, 4);
        self::assertFalse($this->bisa(2), 'pemberi nonaktif');
        $this->kelola->aturAktif($this->kelola->cariId($this->pemilik->id), true, 4);
        $this->kelola->aturAktif($this->vendor, false, 4);
        self::assertFalse($this->bisa(2, $this->kelola->cariId($this->vendor->id)), 'penerima nonaktif');
        $this->kelola->aturAktif($this->kelola->cariId($this->vendor->id), true, 4);
        self::assertTrue($this->bisa(2));

        // Hari terakhir masih berlaku (WIB), besoknya tidak.
        $this->jam('2027-01-31 16:59:00');
        self::assertTrue($this->bisa(2));
        $this->jam('2027-01-31 17:01:00');
        self::assertFalse($this->bisa(2));
        self::assertSame(H::BERAKHIR, $this->h->satu($kode)['status']);
        $this->tolakan(fn () => $this->h->ubah($this->pemilik, $kode, 'rinci', ['kata' => ['x']], '2027-01-30', '', 1), 'lewat');
        $this->h->ubah($this->pemilik, $kode, 'umum', ['kata' => ['tiang', 'odp']], '2027-03-01', '', 1);
        self::assertTrue($this->bisa(2), 'diperpanjang');
        self::assertSame('umum', $this->h->dipakaiOleh(2, $this->vendor, 'kabel')[0]['tingkat']);
        self::assertSame('tiang, odp', $this->h->satu($kode)['cakupan']);

        $this->h->cabut($this->pemilik, $kode, 1);
        self::assertFalse($this->bisa(2));
        $this->tolakan(fn () => $this->h->lanjutkan($this->pemilik, $kode, 1), 'tidak sedang ditangguhkan');
        $this->tolakan(fn () => $this->h->ubah($this->pemilik, $kode, 'rinci', ['kata' => ['x']], null, '', 1), 'sudah selesai');
        self::assertSame([], $this->h->diterima($this->vendor));
        self::assertCount(1, $this->h->diberikan($this->pemilik), 'masih tampil sebagai selesai');
        $this->jam('+31 days');
        self::assertSame([], $this->h->diberikan($this->pemilik));
        self::assertNotSame('', $this->beri('2027-12-31'), 'boleh ditawari lagi');
    }

    public function testTingkatDanPihakDiperiksa(): void
    {
        $this->tolakan(fn () => $this->beri(null, 'regulator', 'rinci'), 'tidak bisa dipakai untuk Regulator');
        $this->tolakan(fn () => $this->beri(null, 'teman'), 'Pilih jenis');
        $this->tolakan(fn () => $this->beri('2020-01-01'), 'lewat');
        $kode = $this->beri();
        $this->tolakan(fn () => $this->beri(), 'belum menjawab');
        // Hanya pihak yang benar yang bisa menjawab atau mengubah.
        $this->tolakan(fn () => $this->h->terima($this->pemilik, $kode, 1), 'tidak ditemukan');
        $this->tolakan(fn () => $this->h->cabut($this->vendor, $kode, 2), 'tidak ditemukan');
        $this->tolakan(fn () => $this->h->ubah($this->vendor, $kode, 'rinci', ['kata' => ['x']], null, '', 2), 'tidak ditemukan');
        $this->tolakan(fn () => $this->h->aturPemakai($this->vendor, $kode, [3], 2), 'Terima aksesnya dulu');
        $this->h->terima($this->vendor, $kode, 2);
        $this->tolakan(fn () => $this->h->tolak($this->vendor, $kode, 2), 'sudah dijawab');
        $this->tolakan(fn () => $this->beri(), 'sudah punya akses');
        // Arah sebaliknya hubungan lain.
        self::assertSame(H::MENUNGGU, $this->h->beri($this->vendor, $this->pemilik, 'kabel', 'regulator', 'umum', ['kata' => ['x']], null, '', 2)['status']);
        self::assertFalse($this->bisa(1, $this->pemilik));
    }

    public function testPenerimaHanyaDariNamaPersis(): void
    {
        self::assertSame($this->vendor->id, $this->h->cariPenerima($this->pemilik, ' cv  vendor ')->id);
        self::assertSame($this->vendor->id, $this->h->cariPenerima($this->pemilik, 'vdr')->id);
        $this->tolakan(fn () => $this->h->cariPenerima($this->pemilik, 'Vendor'), 'Tidak ada organisasi');
        $this->tolakan(fn () => $this->h->cariPenerima($this->pemilik, 'PT Pemilik'), 'organisasi sendiri');
        $this->kelola->buat('lain.test', 'PT Lain', '', '', 1, null);
        $this->tolakan(fn () => $this->h->cariPenerima($this->pemilik, 'PT Lain'), 'Tidak ada organisasi');
        $this->kelola->aturAktif($this->vendor, false, 4);
        $this->tolakan(fn () => $this->h->cariPenerima($this->pemilik, 'CV Vendor'), 'Tidak ada organisasi');
    }

    public function testTidakDijawabKedaluwarsaLaluDitawarkanLagi(): void
    {
        $kode = $this->beri();
        $this->jam('+15 days');
        $this->tolakan(fn () => $this->h->terima($this->vendor, $kode, 2), 'sudah dijawab atau dibatalkan');
        self::assertSame(H::KEDALUWARSA, $this->h->satu($kode)['status']);
        self::assertSame(K::HUB_LEWAT, $this->peristiwa($this->vendor->id)[0]);
        $this->h->kirimUlang($this->pemilik, $kode, 1);
        $this->h->terima($this->vendor, $kode, 2);
        self::assertTrue($this->bisa(2));
    }

    public function testRiwayatKeduaPihakTanpaNamaOrangPihakLain(): void
    {
        $kode = $this->aktif();
        $this->h->aturPemakai($this->vendor, $kode, [3], 2);
        $pemilik = $this->kelola->riwayat($this->pemilik->id);
        $vendor  = $this->kelola->riwayat($this->vendor->id);

        self::assertSame([K::HUB_TERIMA, K::HUB_BERI], array_slice(array_column($pemilik, 'peristiwa'), 0, 2));
        self::assertNull($pemilik[0]['pelaku'], 'nama orang penerima tidak bocor ke pemberi');
        self::assertSame('Nama A', $pemilik[1]['pelaku']);
        self::assertSame('untuk CV Vendor · Vendor, rinci · tiang · sampai 2027-01-31', $pemilik[1]['keterangan']);
        self::assertSame([K::HUB_ORANG, K::HUB_TERIMA, K::HUB_BERI], array_slice(array_column($vendor, 'peristiwa'), 0, 3));
        self::assertSame('Nama C', $vendor[0]['sasaran']);
        self::assertNull($vendor[2]['pelaku'], 'nama orang pemberi tidak bocor ke penerima');
        self::assertStringStartsWith('dari PT Pemilik', $vendor[2]['keterangan']);
    }

    public function testTerakhirDipakaiPalingSeringSekaliSejam(): void
    {
        $kode = $this->aktif();
        $baca = fn (): array => $this->h->dipakaiOleh(2, $this->vendor, 'kabel')[0];
        $this->h->tandaiDipakai($baca());
        $awal = $this->h->satu($kode)['terakhir_dipakai'];
        self::assertSame('2026-12-14 03:00:00', $awal);
        $this->jam('+30 minutes');
        $this->h->tandaiDipakai($baca());
        self::assertSame($awal, $this->h->satu($kode)['terakhir_dipakai']);
        $this->jam('+40 minutes');
        $this->h->tandaiDipakai($baca());
        self::assertSame('2026-12-14 04:10:00', $this->h->satu($kode)['terakhir_dipakai']);
    }

    public function testPemakaiPindahSaatAkunDigabung(): void
    {
        $kode = $this->aktif();
        $this->h->aturPemakai($this->vendor, $kode, [3], 2);
        $g = new GabungAkun($this->db, $this->user, new NamaTabelUser('uji_'), pemindah: [new PemindahOrganisasi()]);
        $g->gabung($this->user->cariId(1), $this->user->cariId(3));
        self::assertSame([1], $this->h->pemakai($this->h->satu($kode)['id']));
    }

    public function testSebelumPasangTidakAdaYangTerbuka(): void
    {
        $this->aktif();
        $this->db->query('DROP TABLE uji_organisasi_hubungan_anggota', Adapter::QUERY_MODE_EXECUTE);
        $this->susun();
        self::assertFalse($this->h->tersedia());
        self::assertFalse($this->bisa(2));
        self::assertSame([], $this->h->diberikan($this->pemilik));
        self::assertSame([], $this->h->kabar(2, self::LINGKUP));
        $this->kelola->keluarkan($this->vendor, 3, 2);
        $this->tolakan(fn () => $this->beri(), 'php dapur pasang');
    }

    public function testPendaftaranSalahDitolak(): void
    {
        $salah = self::pendaftaran();
        $salah['kabel']['jenis']['vendor']['tingkat'] = ['dalam'];
        $this->expectException(InvalidArgumentException::class);
        new DaftarHubungan($salah);
    }

    // ---------------------------------------------------------------- lonceng

    /** @return list<string> */
    private function judul(int $userId): array
    {
        $this->segar();
        $s = new SumberOrganisasi($this->kelola, $this->undangan, self::LINGKUP, '/organisasi', new DateTimeZone('Asia/Jakarta'), $this->h);

        return array_map(static fn ($n): string => $n->judul, $s->daftar((new ServerRequest())->withAttribute(User::class, $this->user->cariId($userId)), 50));
    }

    public function testLonceng(): void
    {
        $kode = $this->beri('2027-01-31');
        self::assertSame(['PT Pemilik menawarkan akses ke datanya'], $this->judul(2));
        self::assertSame([], $this->judul(3), 'bukan admin');
        $this->h->terima($this->vendor, $kode, 2);
        self::assertSame([], $this->judul(2));
        self::assertSame(['CV Vendor menerima akses'], $this->judul(1));
        $this->jam('+8 days');
        self::assertSame([], $this->judul(1));
        $this->h->tangguhkan($this->pemilik, $kode, 1);
        self::assertSame(['Akses dari PT Pemilik ditangguhkan'], $this->judul(2));
        $this->h->lanjutkan($this->pemilik, $kode, 1);
        self::assertSame([], [...$this->judul(1), ...$this->judul(2)], 'dilanjutkan bukan jawaban baru');
        $this->jam('2027-01-28 03:00:00');
        self::assertSame(['Akses untuk CV Vendor berakhir 3 hari lagi'], $this->judul(1));
        self::assertSame(['Akses dari PT Pemilik berakhir 3 hari lagi'], $this->judul(2));
    }

    public function testAdminWebsiteMengaturDikabarkanKePemberi(): void
    {
        $this->h->beri($this->pemilik, $this->vendor, 'kabel', 'vendor', 'rinci', ['kata' => ['tiang']], null, '', 4, '', true);
        self::assertSame(['Admin Website Nama D mengatur akses antar organisasi di PT Pemilik'], $this->judul(1));
        self::assertSame(K::HUB_WEBSITE, $this->peristiwa($this->pemilik->id)[0]);
    }

    // ---------------------------------------------------------------- halaman

    private function halaman(int $userId, Organisasi $o, string $metode = 'GET', array $isi = []): ResponseInterface
    {
        $this->segar();
        $penyaji = new class ($this->catat(...)) implements PenyajiHalaman {
            public function __construct(private readonly \Closure $catat)
            {
            }

            public function halaman(string $template, ServerRequestInterface $request, array $data = [], int $status = 200): ResponseInterface
            {
                ($this->catat)($template, $data);

                return new EmptyResponse($status);
            }
        };
        $handler = new HubunganHandler(
            $this->kelola, $this->izin, new OrganisasiAktif($this->kelola), $penyaji, self::LINGKUP, '/organisasi',
            new DateTimeZone('Asia/Jakarta'), $this->user, $this->undangan, $this->h,
        );
        $r = (new ServerRequest(method: $metode, uri: '/'))
            ->withAttribute(User::class, $this->user->cariId($userId))->withAttribute(Sesi::class, $this->sesi)
            ->withAttribute(WajibMasukMiddleware::ATRIBUT_PERAN, $this->user->peran($userId, self::LINGKUP))->withAttribute('kode', $o->kode);

        return $handler->handle($metode === 'POST'
            ? $r->withParsedBody([TokenCsrf::FIELD => (new TokenCsrf($this->sesi))->token()] + $isi)
            : $r->withQueryParams($isi));
    }

    /** @param array<string, mixed> $data */
    private function catat(string $templat, array $data): void
    {
        $this->templat = $templat;
        $this->data    = $data;
    }

    private const ISI = ['modul' => 'kabel', 'penerima' => 'VDR', 'jenis' => 'vendor', 'tingkat' => 'rinci', 'berakhir' => '2027-01-31', 'cakupan' => ['kata' => ['tiang']]];

    public function testHalamanHanyaUntukYangBerwenang(): void
    {
        self::assertSame(200, $this->halaman(1, $this->pemilik)->getStatusCode());
        self::assertSame(404, $this->halaman(2, $this->pemilik)->getStatusCode(), 'orang luar');
        self::assertSame(403, $this->halaman(3, $this->vendor)->getStatusCode());
        $this->kelola->aturPeranModul($this->vendor, 3, [Wewenang::STAFF], 2);
        self::assertSame(403, $this->halaman(3, $this->vendor)->getStatusCode(), 'Staff Administrasi tidak memberi akses ke luar');
        self::assertSame(403, $this->halaman(3, $this->vendor, 'POST', ['aksi' => 'simpan'] + self::ISI)->getStatusCode());
        self::assertSame(200, $this->halaman(4, $this->pemilik)->getStatusCode(), 'admin website');
    }

    public function testTinjauTidakMenyimpanLaluSimpan(): void
    {
        self::assertSame(200, $this->halaman(1, $this->pemilik, 'POST', ['aksi' => 'tinjau'] + self::ISI)->getStatusCode());
        self::assertSame(HubunganHandler::TEMPLATE_TINJAU, $this->templat);
        self::assertSame('CV Vendor', $this->data['penerima']->nama, 'nama lengkap ditampilkan');
        self::assertSame([], $this->h->diberikan($this->pemilik));
        $isian = $this->data['isian'];
        self::assertContains(['cakupan[kata][0]', 'tiang'], $isian);

        // Tanggal harus dipilih; "tanpa batas" harus ditekan sendiri.
        self::assertSame(422, $this->halaman(1, $this->pemilik, 'POST', ['aksi' => 'simpan', 'berakhir' => ''] + self::ISI)->getStatusCode());
        self::assertStringContainsString('Tanpa batas waktu', $this->data['galat']);
        self::assertSame(422, $this->halaman(1, $this->pemilik, 'POST', ['aksi' => 'simpan', 'cakupan' => []] + self::ISI)->getStatusCode());
        self::assertSame(302, $this->halaman(1, $this->pemilik, 'POST', ['aksi' => 'simpan', 'berakhir' => '', 'tanpa_batas' => '1'] + self::ISI)->getStatusCode());
        $h = $this->h->diberikan($this->pemilik)[0];
        self::assertNull($h['berakhir']);

        // Regulator hanya punya satu tingkat, jadi kiriman tingkat lain diabaikan.
        $this->h->cabut($this->pemilik, $h['kode'], 1);
        $this->halaman(1, $this->pemilik, 'POST', ['aksi' => 'simpan', 'jenis' => 'regulator', 'tingkat' => 'rinci'] + self::ISI);
        self::assertSame('umum', $this->h->diterima($this->vendor)[0]['tingkat']);
    }

    public function testPemegangIzinTidakBisaMemilihDirinyaSendiri(): void
    {
        $kode = $this->aktif();
        $this->kelola->aturPeranModul($this->vendor, 3, ['kabel.pemantau', 'kabel.humas'], 2);
        $saya = $this->user->cariId(3)->kode;
        self::assertSame(200, $this->halaman(3, $this->vendor, 'GET', ['orang' => $kode])->getStatusCode());
        self::assertTrue(array_column($this->data['anggota'], 'terkunci', 'kode')[$saya]);
        $this->halaman(3, $this->vendor, 'POST', ['aksi' => 'orang', 'kode' => $kode, 'orang' => [$saya]]);
        self::assertFalse($this->bisa(3));
        $this->halaman(2, $this->vendor, 'POST', ['aksi' => 'orang', 'kode' => $kode, 'orang' => [$saya]]);
        self::assertTrue($this->bisa(3));
        // Dan tidak bisa mencabut dirinya, atau kehilangan pilihannya saat ia menyimpan form itu.
        $this->halaman(3, $this->vendor, 'POST', ['aksi' => 'orang', 'kode' => $kode]);
        self::assertTrue($this->bisa(3));
    }

    public function testKodeHubunganOrganisasiLainDitolak(): void
    {
        $kode = $this->aktif();
        self::assertSame(404, $this->halaman(2, $this->vendor, 'GET', ['ubah' => $kode])->getStatusCode(), 'penerima tidak bisa mengubah cakupan');
        self::assertSame(404, $this->halaman(1, $this->pemilik, 'GET', ['orang' => $kode])->getStatusCode());
        $this->halaman(2, $this->vendor, 'POST', ['aksi' => 'cabut', 'kode' => $kode]);
        self::assertStringContainsString('tidak ditemukan', $this->sesi->ambil(HandlerOrganisasi::SESI_GALAT));
        self::assertTrue($this->bisa(2));
    }
}
