<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use Laminas\Db\Adapter\Adapter;

/** Masa berlaku keanggotaan dan peran modul, penangguhan, dan pengaman admin tetap terakhir. */
final class MasaBerlakuTest extends Basis
{
    private Organisasi $o;

    protected function setUp(): void
    {
        parent::setUp();
        // a = admin, b = anggota (teknisi), c = anggota (pemantau).
        $this->o = $this->kelola->buat(self::LINGKUP, 'PT Contoh', '', '', 1, 1);
        $this->kelola->tambahAnggota($this->o, 2, K::PERAN_ANGGOTA, 1, '', null, ['kabel.teknisi']);
        $this->kelola->tambahAnggota($this->o, 3, K::PERAN_ANGGOTA, 1, '', null, ['kabel.pemantau']);
    }

    public function testKeanggotaanBerakhirMenghentikanHak(): void
    {
        self::assertTrue($this->kelola->lengkap());
        $this->kelola->aturMasaBerlaku($this->o, 2, '2026-12-20', 1);
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.ajukan'));
        self::assertSame('2026-12-20', $this->kelola->keanggotaan($this->o->id, 2)['berakhir']);

        // 20 Des 23.59 WIB: hari terakhir masih berlaku.
        $this->jam('2026-12-20 16:59:00');
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.lihat'), 'tanggal berakhir adalah hari terakhir berlaku');
        self::assertCount(1, $this->kelola->untukUser(2, self::LINGKUP));

        // 21 Des 00.00 WIB (masih 20 Des di UTC): sudah lewat menurut zona waktu website.
        $this->jam('2026-12-20 17:00:00');
        self::assertSame([], $this->izin->izinUser(2, $this->o));
        self::assertSame([], $this->kelola->untukUser(2, self::LINGKUP), 'organisasinya tidak bisa dipakai lagi');
        $k = $this->kelola->keanggotaan($this->o->id, 2);
        self::assertTrue($k['aktif'], 'tetap terdaftar');
        self::assertFalse($k['berlaku']);
        self::assertSame(K::STATUS_BERAKHIR, $k['status']);
        self::assertSame(['kabel.teknisi'], array_keys($k['peran_rinci']), 'perannya tetap tersimpan');

        $tidak = $this->kelola->tidakBerlaku(2, self::LINGKUP);
        self::assertCount(1, $tidak);
        self::assertSame(K::STATUS_BERAKHIR, $tidak[0]['status']);
        self::assertSame('2026-12-20', $tidak[0]['berakhir']);
        self::assertNull((new OrganisasiAktif($this->kelola))->untuk(new SesiUji(), 2, self::LINGKUP));

        // Diperpanjang: hak kembali tanpa mengatur ulang peran.
        $this->kelola->aturMasaBerlaku($this->o, 2, '2027-01-31', 1);
        $this->jam('+1 minute');
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.ajukan'));
        $this->kelola->aturMasaBerlaku($this->o, 2, null, 1);
        self::assertNull($this->kelola->keanggotaan($this->o->id, 2)['berakhir']);
        self::assertSame([K::MASA_BERLAKU, K::MASA_BERLAKU, K::MASA_BERLAKU], array_slice($this->peristiwa($this->o->id), 0, 3));
    }

    public function testTanggalTidakSahAtauSudahLewatDitolak(): void
    {
        foreach (['2026-12-13', '2026-02-30', '14-12-2026', 'besok'] as $tanggal) {
            try {
                $this->kelola->aturMasaBerlaku($this->o, 2, $tanggal, 1);
                self::fail("tanggal {$tanggal} harus ditolak");
            } catch (GagalOrganisasi $e) {
                self::assertStringContainsString('Tanggal berakhir', $e->getMessage());
            }
        }
        // Hari ini boleh: berlaku sampai akhir hari ini.
        $this->kelola->aturMasaBerlaku($this->o, 2, '2026-12-14', 1);
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.lihat'));
    }

    public function testPeranModulBerakhirSendiri(): void
    {
        $this->kelola->aturPeranModul($this->o, 2, ['kabel.teknisi', 'kabel.pemantau'], 1, '', ['kabel.teknisi' => '2026-12-15', 'kabel.pemantau' => '']);
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.ajukan'));
        self::assertStringContainsString('kabel.teknisi (sampai 2026-12-15)', $this->kelola->riwayat($this->o->id)[0]['keterangan']);

        // Menyimpan hal yang sama tidak menambah riwayat.
        $jumlah = count($this->kelola->riwayat($this->o->id));
        $this->kelola->aturPeranModul($this->o, 2, ['kabel.pemantau', 'kabel.teknisi'], 1, '', ['kabel.teknisi' => '2026-12-15']);
        self::assertCount($jumlah, $this->kelola->riwayat($this->o->id));

        $this->jam('2026-12-16 03:00:00');
        self::assertFalse($this->izin->boleh(2, $this->o, 'kabel.aset.ajukan'), 'peran teknisi sudah berakhir');
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.lihat'), 'peran pemantau tanpa batas');
        $k = $this->kelola->keanggotaan($this->o->id, 2);
        self::assertSame(['kabel.pemantau'], $k['peran_modul']);
        self::assertFalse($k['peran_rinci']['kabel.teknisi']['berlaku']);
        self::assertSame('2026-12-15', $k['peran_rinci']['kabel.teknisi']['berakhir']);

        $baris = array_values(array_filter($this->kelola->anggota($this->o->id), static fn (array $a): bool => $a['user_id'] === 2))[0];
        self::assertSame(['kabel.pemantau'], $baris['peran_modul']);
        self::assertSame(['kabel.pemantau', 'kabel.teknisi'], array_keys($baris['peran_rinci']));
    }

    public function testTangguhkanDanAktifkanLagi(): void
    {
        $this->kelola->tangguhkan($this->o, 2, '  cuti   panjang ', 1);
        $k = $this->kelola->keanggotaan($this->o->id, 2);
        self::assertSame(K::STATUS_TANGGUH, $k['status']);
        self::assertFalse($k['berlaku']);
        self::assertSame(['kabel.teknisi'], array_keys($k['peran_rinci']), 'peran tetap tersimpan');
        self::assertSame([], (new \AdeMS\Dapur\Organisasi\Izin($this->kelola))->izinUser(2, $this->o));
        self::assertSame([], $this->kelola->untukUser(2, self::LINGKUP));
        self::assertSame(K::STATUS_TANGGUH, $this->kelola->tidakBerlaku(2, self::LINGKUP)[0]['status']);
        self::assertSame('cuti panjang', $this->kelola->riwayat($this->o->id)[0]['keterangan']);

        $this->kelola->lanjutkan($this->o, 2, 1);
        self::assertTrue((new \AdeMS\Dapur\Organisasi\Izin($this->kelola))->boleh(2, $this->o, 'kabel.aset.ajukan'));
        self::assertSame([K::LANJUTKAN, K::TANGGUHKAN], array_slice($this->peristiwa($this->o->id), 0, 2));

        // Anggota yang dikeluarkan tidak bisa ditangguhkan.
        $this->kelola->keluarkan($this->o, 3, 1);
        $this->expectException(GagalOrganisasi::class);
        $this->kelola->tangguhkan($this->o, 3, '', 1);
    }

    public function testAdminTetapTerakhirDijaga(): void
    {
        // Admin satu-satunya tidak bisa ditangguhkan atau diberi tanggal berakhir.
        foreach ([
            fn () => $this->kelola->tangguhkan($this->o, 1, '', 1),
            fn () => $this->kelola->aturMasaBerlaku($this->o, 1, '2027-01-01', 1),
            fn () => $this->kelola->ubahPeran($this->o, 1, K::PERAN_ANGGOTA, 1),
            fn () => $this->kelola->keluarkan($this->o, 1, 1),
        ] as $n => $aksi) {
            try {
                $aksi();
                self::fail("aksi {$n} harus ditolak");
            } catch (GagalOrganisasi $e) {
                self::assertStringContainsString('dmin', $e->getMessage());
            }
        }

        // Dengan admin tetap kedua, admin pertama boleh diberi tanggal berakhir...
        $this->kelola->ubahPeran($this->o, 2, K::PERAN_ADMIN, 1);
        self::assertSame(2, $this->kelola->jumlahAdmin($this->o->id));
        $this->kelola->aturMasaBerlaku($this->o, 1, '2027-01-01', 1);
        self::assertSame(1, $this->kelola->jumlahAdmin($this->o->id), 'admin bertanggal berakhir bukan admin tetap');
        self::assertTrue($this->izin->adalahAdmin(1, $this->o), 'tetapi masih admin sampai tanggalnya lewat');

        // ...dan sekarang admin kedua yang menjadi admin tetap terakhir.
        try {
            $this->kelola->tangguhkan($this->o, 2, '', 1);
            self::fail('admin tetap terakhir tidak boleh ditangguhkan');
        } catch (GagalOrganisasi) {
        }
        try {
            $this->kelola->ubahPeran($this->o, 2, K::PERAN_ANGGOTA, 1);
            self::fail('admin tetap terakhir tidak boleh diturunkan');
        } catch (GagalOrganisasi) {
        }
        // Admin yang bukan admin tetap boleh diturunkan atau dikeluarkan.
        $this->kelola->keluarkan($this->o, 1, 2);
        self::assertSame(1, $this->kelola->jumlahAdmin($this->o->id));
    }

    public function testPengingatAkanBerakhir(): void
    {
        $this->kelola->aturMasaBerlaku($this->o, 2, '2026-12-17', 1);                                         // 3 hari lagi
        $this->kelola->aturPeranModul($this->o, 3, ['kabel.pemantau'], 1, '', ['kabel.pemantau' => '2026-12-19']); // 5 hari lagi
        $this->kelola->tambahAnggota($this->o, 4, K::PERAN_ANGGOTA, 1, '', '2026-12-30');                    // di luar seminggu

        $admin = $this->kelola->akanBerakhir(1, self::LINGKUP, 7);
        self::assertSame([['anggota', 2, '2026-12-17', false], ['peran', 3, '2026-12-19', false]], array_map(
            static fn (array $b): array => [$b['jenis'], $b['user_id'], $b['berakhir'], $b['saya']],
            $admin,
        ));
        self::assertSame('kabel.pemantau', $admin[1]['peran']);

        // Anggota biasa hanya diingatkan tentang dirinya sendiri.
        $b = $this->kelola->akanBerakhir(2, self::LINGKUP, 7);
        self::assertCount(1, $b);
        self::assertTrue($b[0]['saya']);
        self::assertSame([['peran', true]], array_map(static fn (array $x): array => [$x['jenis'], $x['saya']], $this->kelola->akanBerakhir(3, self::LINGKUP, 7)));
        self::assertSame([], $this->kelola->akanBerakhir(4, self::LINGKUP, 7));
        self::assertSame([], $this->kelola->akanBerakhir(1, 'uang.test', 7), 'website lain');

        // Yang ditangguhkan atau sudah lewat tidak diingatkan lagi.
        $this->kelola->tangguhkan($this->o, 2, '', 1);
        self::assertCount(1, $this->kelola->akanBerakhir(1, self::LINGKUP, 7));
        $this->jam('2026-12-21 03:00:00');
        self::assertSame([], $this->kelola->akanBerakhir(1, self::LINGKUP, 7));
    }

    /** Sesudah paket diperbarui tetapi "php dapur pasang" belum dijalankan, organisasi berjalan seperti 1.0. */
    public function testTabelLamaTetapBerjalanSampaiDipasang(): void
    {
        // Database baru dengan tabel organisasi bentuk 1.0: tanpa kolom masa berlaku dan tanpa tabel undangan.
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $this->db->query('PRAGMA foreign_keys = ON', Adapter::QUERY_MODE_EXECUTE);
        $this->pasang();
        foreach (['uji_organisasi_undangan', 'uji_organisasi_peran', 'uji_organisasi_anggota'] as $tabel) {
            $this->db->query("DROP TABLE {$tabel}", Adapter::QUERY_MODE_EXECUTE);
        }
        $this->db->query('CREATE TABLE uji_organisasi_anggota (id INTEGER PRIMARY KEY AUTOINCREMENT, organisasi_id INTEGER NOT NULL, user_id INTEGER NOT NULL,'
            . " peran VARCHAR(20) NOT NULL DEFAULT 'anggota', aktif SMALLINT NOT NULL DEFAULT 1, dibuat_pada DATETIME NOT NULL, UNIQUE (organisasi_id, user_id))", Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE uji_organisasi_peran (anggota_id INTEGER NOT NULL, peran VARCHAR(100) NOT NULL, PRIMARY KEY (anggota_id, peran))', Adapter::QUERY_MODE_EXECUTE);
        foreach (['a', 'b'] as $n) {
            $this->db->query('INSERT INTO uji_user (email, nama, kata_sandi, aktif, dibuat_pada) VALUES (?, ?, ?, 1, ?)', ["{$n}@contoh.test", strtoupper($n), 'x', '2026-01-01 00:00:00']);
        }
        $this->susun();

        self::assertTrue($this->kelola->tersedia());
        self::assertFalse($this->kelola->lengkap());
        self::assertFalse($this->undangan->tersedia());

        $o = $this->kelola->buat(self::LINGKUP, 'PT Lama', '', '', 1, 1);
        $this->kelola->tambahAnggota($o, 2, K::PERAN_ANGGOTA, 1, '', null, ['kabel.teknisi']);
        self::assertTrue($this->izin->boleh(2, $o, 'kabel.aset.ajukan'));
        self::assertTrue($this->izin->adalahAdmin(1, $o));
        self::assertCount(1, $this->kelola->untukUser(2, self::LINGKUP));
        self::assertCount(2, $this->kelola->anggota($o->id));
        self::assertSame([], $this->kelola->tidakBerlaku(2, self::LINGKUP));
        self::assertSame([], $this->kelola->akanBerakhir(1, self::LINGKUP));
        self::assertSame([], $this->undangan->untukUser(2, self::LINGKUP));
        $this->kelola->aturPeranModul($o, 2, ['kabel.pemantau'], 1);
        self::assertSame(['kabel.pemantau'], $this->kelola->keanggotaan($o->id, 2)['peran_modul']);

        foreach ([
            fn () => $this->kelola->aturMasaBerlaku($o, 2, '2027-01-01', 1),
            fn () => $this->kelola->tangguhkan($o, 2, '', 1),
            fn () => $this->kelola->aturPeranModul($o, 2, ['kabel.pemantau'], 1, '', ['kabel.pemantau' => '2027-01-01']),
            fn () => $this->undangan->undang($o, $this->user->cariId(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 1),
        ] as $n => $aksi) {
            try {
                $aksi();
                self::fail("aksi {$n} harus meminta pasang");
            } catch (GagalOrganisasi $e) {
                self::assertSame(K::PESAN_PERLU_PASANG, $e->getMessage());
            }
        }

        // Sesudah pasang: kolom dan tabel baru ditambahkan, data lama utuh.
        $this->pasang();
        $this->susun();
        self::assertTrue($this->kelola->lengkap());
        self::assertTrue($this->izin->boleh(2, $o, 'kabel.aset.lihat'));
        $this->kelola->aturMasaBerlaku($o, 2, '2027-01-01', 1);
        self::assertSame('2027-01-01', $this->kelola->keanggotaan($o->id, 2)['berakhir']);
    }
}
