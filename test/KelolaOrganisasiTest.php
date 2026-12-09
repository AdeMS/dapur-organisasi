<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\Pemasang;
use AdeMS\Dapur\Organisasi\DaftarIzin;
use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\NamaTabel;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\OrganisasiSkema;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\UserSkema;
use InvalidArgumentException;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

/** Organisasi, anggota, peran dasar, peran modul, izin, dan organisasi aktif. */
final class KelolaOrganisasiTest extends TestCase
{
    private K $kelola;
    private Izin $izin;

    protected function setUp(): void
    {
        $db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $db->query('PRAGMA foreign_keys = ON', Adapter::QUERY_MODE_EXECUTE);
        $k = new KonteksSkema($db, 'uji_');
        $p = new Pemasang($k, [new UserSkema(), new OrganisasiSkema()]);
        $p->jalankan($p->rencana());
        foreach (['a', 'b', 'c'] as $n) {
            $k->jalankan('INSERT INTO uji_user (email, nama, kata_sandi, aktif, dibuat_pada) VALUES (?, ?, ?, 1, ?)', ["{$n}@contoh.test", strtoupper($n), 'x', '2026-01-01 00:00:00']);
        }

        $this->kelola = new K($db, new NamaTabel('uji_'), new DaftarIzin([
            'izin'  => ['kabel.aset.lihat' => 'Melihat aset', 'kabel.aset.ajukan' => 'Mengajukan perubahan', 'kabel.aset.setujui' => 'Menyetujui'],
            'peran' => [
                'kabel.teknisi'   => ['label' => 'Teknisi', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat', 'kabel.aset.ajukan']],
                'kabel.pemantau'  => ['label' => 'Pemantau', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat']],
            ],
        ]));
        $this->izin = new Izin($this->kelola);
    }

    public function testBuatDenganAdminPertama(): void
    {
        self::assertTrue($this->kelola->tersedia());
        $o = $this->kelola->buat('kabel.test', '  PT  Contoh ', 'Contoh', '', 1, 1);

        self::assertSame('PT Contoh', $o->nama, 'spasi dirapikan');
        self::assertTrue(K::kodeSah($o->kode));
        self::assertSame(1, $this->kelola->jumlahAdmin($o->id));
        self::assertSame($o->id, $this->kelola->cariKode('kabel.test', $o->kode)?->id);
        self::assertNull($this->kelola->cariKode('uang.test', $o->kode), 'organisasi website lain tidak terlihat');

        $this->expectException(GagalOrganisasi::class);
        $this->kelola->buat('kabel.test', 'pt contoh', '', '', 2, 1);
    }

    public function testInisialBolehKosongDanUnikPerWebsite(): void
    {
        $o = $this->kelola->buat('kabel.test', 'PT. Asianet Media Teknologi', 'Asianet', ' AMT ', 1, 1);
        self::assertSame('AMT', $o->inisial, 'spasi di ujung dibuang');
        self::assertSame('Asianet · AMT', $o->keteranganNama());

        $tanpa = $this->kelola->buat('kabel.test', 'PT Contoh', '', '', 1, 1);
        self::assertNull($tanpa->inisial);
        self::assertSame('', $tanpa->keteranganNama());

        // Inisial yang sama boleh di website lain, tidak boleh di website yang sama (huruf kecil dianggap sama).
        self::assertSame('AMT', $this->kelola->buat('uang.test', 'PT Lain', '', 'AMT', 1, 1)->inisial);
        try {
            $this->kelola->buat('kabel.test', 'PT Lain', '', 'amt', 1, 1);
            self::fail('inisial kembar harus ditolak');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('sudah dipakai', $e->getMessage());
        }

        // Ubah: inisial sendiri tetap boleh, inisial organisasi lain ditolak, kosong menghapus.
        $this->kelola->ubah($o, $o->nama, 'Asianet', 'amt', 1);
        self::assertSame('amt', $this->kelola->cariId($o->id)?->inisial);
        try {
            $this->kelola->ubah($tanpa, $tanpa->nama, '', 'AMT', 1);
            self::fail('inisial organisasi lain harus ditolak');
        } catch (GagalOrganisasi) {
        }
        $this->kelola->ubah($o, $o->nama, 'Asianet', '', 1);
        self::assertNull($this->kelola->cariId($o->id)?->inisial);
    }

    public function testInisialTanpaSpasiDanTerbatas(): void
    {
        foreach (['A M T', str_repeat('A', K::PANJANG_INISIAL_MAKS + 1), 'AMT/1'] as $salah) {
            try {
                $this->kelola->buat('kabel.test', 'PT ' . md5($salah), '', $salah, 1, 1);
                self::fail("inisial '{$salah}' harus ditolak");
            } catch (GagalOrganisasi) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame('PT-AMT&1.', $this->kelola->buat('kabel.test', 'PT Benar', '', 'PT-AMT&1.', 1, 1)->inisial);
    }

    public function testNamaSamaBolehDiWebsiteLain(): void
    {
        $this->kelola->buat('kabel.test', 'PT Contoh', '', '', 1, 1);
        $o = $this->kelola->buat('uang.test', 'PT Contoh', '', '', 1, 1);
        self::assertSame('uang.test', $o->lingkup);
    }

    public function testAdminTerakhirDijaga(): void
    {
        $o = $this->kelola->buat('kabel.test', 'PT Contoh', '', '', 1, 1);
        $this->kelola->tambahAnggota($o, 2, K::PERAN_ANGGOTA, 1);

        foreach ([fn () => $this->kelola->ubahPeran($o, 1, K::PERAN_ANGGOTA, 1), fn () => $this->kelola->keluarkan($o, 1, 1)] as $aksi) {
            try {
                $aksi();
                self::fail('admin terakhir seharusnya dijaga');
            } catch (GagalOrganisasi) {
                self::addToAssertionCount(1);
            }
        }

        $this->kelola->ubahPeran($o, 2, K::PERAN_ADMIN, 1);
        $this->kelola->keluarkan($o, 1, 2);
        self::assertSame([2], array_column($this->kelola->anggota($o->id), 'user_id'));
    }

    public function testIzinMenurutPeran(): void
    {
        $o = $this->kelola->buat('kabel.test', 'PT Contoh', '', '', 1, 1);
        $this->kelola->tambahAnggota($o, 2, K::PERAN_ANGGOTA, 1);

        self::assertTrue($this->izin->boleh(1, $o, 'kabel.aset.setujui'), 'admin organisasi boleh semua izin');
        self::assertFalse($this->izin->boleh(2, $o, 'kabel.aset.lihat'), 'anggota tanpa peran modul');
        self::assertFalse($this->izin->boleh(3, $o, 'kabel.aset.lihat'), 'bukan anggota');

        $this->kelola->aturPeranModul($o, 2, ['kabel.teknisi'], 1);
        $izin = new Izin($this->kelola);
        self::assertTrue($izin->boleh(2, $o, 'kabel.aset.ajukan'));
        self::assertFalse($izin->boleh(2, $o, 'kabel.aset.setujui'));
        self::assertFalse($izin->boleh(2, $o, 'kabel.tidak.ada'));

        $this->expectException(GagalOrganisasi::class);
        $this->kelola->aturPeranModul($o, 2, ['kabel.tidak_dikenal'], 1);
    }

    public function testOrganisasiNonaktifTanpaIzin(): void
    {
        $o = $this->kelola->buat('kabel.test', 'PT Contoh', '', '', 1, 1);
        $this->kelola->aturAktif($o, false, 1);
        $o = $this->kelola->cariId($o->id);
        self::assertNotNull($o);

        self::assertFalse((new Izin($this->kelola))->boleh(1, $o, 'kabel.aset.lihat'));
        self::assertSame([], $this->kelola->untukUser(1, 'kabel.test'));
    }

    public function testKeluarLaluMasukLagiTanpaPeranLama(): void
    {
        $o = $this->kelola->buat('kabel.test', 'PT Contoh', '', '', 1, 1);
        $this->kelola->tambahAnggota($o, 2, K::PERAN_ANGGOTA, 1);
        $this->kelola->aturPeranModul($o, 2, ['kabel.teknisi'], 1);
        $this->kelola->keluarkan($o, 2, 1);
        self::assertSame([], $this->kelola->untukUser(2, 'kabel.test'));

        $this->kelola->tambahAnggota($o, 2, K::PERAN_ANGGOTA, 1);
        self::assertSame([], $this->kelola->keanggotaan($o->id, 2)['peran_modul'] ?? null);

        $peristiwa = array_column($this->kelola->riwayat($o->id), 'peristiwa');
        self::assertSame([K::TAMBAH, K::KELUARKAN, K::PERAN_MODUL, K::TAMBAH, K::TAMBAH, K::BUAT], $peristiwa);
    }

    public function testSatuUserBanyakOrganisasiDanOrganisasiAktif(): void
    {
        $a = $this->kelola->buat('kabel.test', 'Vendor A', '', '', 2, 1);
        $b = $this->kelola->buat('kabel.test', 'Vendor B', '', '', 2, 1);
        $sesi  = new SesiUji();
        $aktif = new OrganisasiAktif($this->kelola);

        self::assertSame('Vendor A', $aktif->untuk($sesi, 2, 'kabel.test')['organisasi']->nama ?? null, 'bawaan: urut nama pertama');
        self::assertTrue($aktif->pilih($sesi, 2, 'kabel.test', $b->kode));
        self::assertSame('Vendor B', $aktif->untuk($sesi, 2, 'kabel.test')['organisasi']->nama ?? null);
        self::assertFalse($aktif->pilih($sesi, 3, 'kabel.test', $b->kode), 'bukan anggota');

        $this->kelola->aturAktif($b, false, 1);
        self::assertSame('Vendor A', $aktif->untuk($sesi, 2, 'kabel.test')['organisasi']->nama ?? null, 'pilihan yang tidak berlaku diabaikan');
        self::assertNull($aktif->untuk($sesi, 3, 'kabel.test'));
        self::assertNotSame($a->kode, $b->kode);
    }

    public function testDaftarIzinMenolakIzinTakTerdaftar(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new DaftarIzin(['izin' => ['kabel.lihat' => 'Lihat'], 'peran' => ['kabel.x' => ['label' => 'X', 'izin' => ['kabel.ubah']]]]);
    }

    public function testHapusAkunMenghapusKeanggotaan(): void
    {
        $o = $this->kelola->buat('kabel.test', 'PT Contoh', '', '', 1, 1);
        $this->kelola->tambahAnggota($o, 3, K::PERAN_ANGGOTA, 1);
        $db = (new \ReflectionProperty(K::class, 'db'))->getValue($this->kelola);
        $db->query('DELETE FROM uji_user WHERE id = 3', Adapter::QUERY_MODE_EXECUTE);

        self::assertSame([1], array_column($this->kelola->anggota($o->id), 'user_id'));
    }
}

/** Session di memori untuk uji. */
final class SesiUji implements Sesi
{
    /** @var array<string, mixed> */
    private array $isi = [];

    public function ambil(string $kunci): mixed
    {
        return $this->isi[$kunci] ?? null;
    }

    public function simpan(string $kunci, mixed $nilai): void
    {
        $this->isi[$kunci] = $nilai;
    }

    public function hapus(string $kunci): void
    {
        unset($this->isi[$kunci]);
    }

    public function gantiId(): void
    {
    }

    public function hancurkan(): void
    {
        $this->isi = [];
    }
}
