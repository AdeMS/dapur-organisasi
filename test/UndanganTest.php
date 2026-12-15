<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\KelolaUndangan as U;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\User\BatasanDomain;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\User;

/** Undangan menjadi anggota: diundang, lalu menerima atau menolak; batal, kirim ulang, dan kedaluwarsa. */
final class UndanganTest extends Basis
{
    private Organisasi $o;

    protected function setUp(): void
    {
        parent::setUp();
        $this->o = $this->kelola->buat(self::LINGKUP, 'PT Contoh', '', '', 1, 1);   // a = admin
    }

    private function akun(int $id): User
    {
        return $this->user->cariId($id) ?? self::fail("akun {$id} tidak ada");
    }

    public function testDiundangBelumMenjadiAnggotaSampaiMenerima(): void
    {
        self::assertTrue($this->undangan->tersedia());
        self::assertNull($this->user->peran(2, self::LINGKUP), 'b belum punya akses ke website ini');

        $u = $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, ['kabel.teknisi', 'kabel.teknisi'], '2027-06-30', 1, '10.0.0.1');
        self::assertTrue(K::kodeSah($u['kode']));
        self::assertSame(U::MENUNGGU, $u['status']);
        self::assertSame(['kabel.teknisi'], $u['peran_modul']);
        self::assertSame('2027-06-30', $u['berakhir']);
        self::assertSame('Nama A', $u['pengundang']);
        self::assertSame('2026-12-28 03:00:00', $u['kedaluwarsa_pada'], 'berlaku 14 hari');
        self::assertFalse($u['akun_baru']);

        // Belum anggota, belum punya hak, tetapi sudah bisa masuk ke website untuk menjawab.
        self::assertNull($this->kelola->keanggotaan($this->o->id, 2));
        self::assertSame([], $this->izin->izinUser(2, $this->o));
        self::assertSame([], $this->kelola->untukUser(2, self::LINGKUP));
        self::assertSame(DaftarUser::PERAN_ANGGOTA, $this->user->peran(2, self::LINGKUP));

        $milik = $this->undangan->untukUser(2, self::LINGKUP);
        self::assertCount(1, $milik);
        self::assertSame($this->o->id, $milik[0]['organisasi']->id);
        self::assertSame([], $this->undangan->untukUser(2, 'uang.test'), 'website lain tidak melihatnya');
        self::assertSame([], $this->undangan->untukUser(3, self::LINGKUP));
        self::assertCount(1, $this->undangan->untukOrganisasi($this->o->id));

        $o = $this->undangan->terima($u['kode'], 2, '10.0.0.2');
        self::assertSame($this->o->id, $o->id);
        $this->jam('+1 second');
        $k = $this->kelola->keanggotaan($this->o->id, 2);
        self::assertTrue($k['berlaku']);
        self::assertSame(K::PERAN_ANGGOTA, $k['peran']);
        self::assertSame('2027-06-30', $k['berakhir']);
        self::assertSame(['kabel.teknisi'], $k['peran_modul']);
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.ajukan'));

        self::assertSame(U::DITERIMA, $this->undangan->satu($u['kode'])['status']);
        self::assertSame([], $this->undangan->untukUser(2, self::LINGKUP));
        self::assertSame([], $this->undangan->untukOrganisasi($this->o->id));
        self::assertSame([K::TERIMA, K::UNDANG], array_slice($this->peristiwa($this->o->id), 0, 2));
        self::assertStringContainsString('sampai 2027-06-30; kabel.teknisi', $this->kelola->riwayat($this->o->id)[0]['keterangan']);

        // Pengundang dikabari; undangan yang sama tidak bisa dijawab dua kali.
        $hasil = $this->undangan->hasilUntukPengundang(1, self::LINGKUP);
        self::assertSame([[U::DITERIMA, 'Nama B']], array_map(static fn (array $h): array => [$h['status'], $h['nama']], $hasil));
        $this->expectException(GagalOrganisasi::class);
        $this->undangan->terima($u['kode'], 2);
    }

    public function testMenolakLaluDiundangLagi(): void
    {
        $u = $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
        $this->undangan->tolak($u['kode'], 2);

        self::assertNull($this->kelola->keanggotaan($this->o->id, 2));
        self::assertSame(U::DITOLAK, $this->undangan->satu($u['kode'])['status']);
        self::assertSame(K::TOLAK, $this->peristiwa($this->o->id)[0]);
        self::assertSame(U::DITOLAK, $this->undangan->hasilUntukPengundang(1, self::LINGKUP)[0]['status']);
        try {
            $this->undangan->terima($u['kode'], 2);
            self::fail('undangan yang ditolak tidak bisa diterima');
        } catch (GagalOrganisasi) {
        }

        // Boleh diundang lagi dengan undangan baru.
        $baru = $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ADMIN, ['kabel.teknisi'], null, 1);
        self::assertNotSame($u['kode'], $baru['kode']);
        self::assertSame([], $baru['peran_modul'], 'admin tidak perlu peran modul');
        $this->undangan->terima($baru['kode'], 2);
        self::assertTrue($this->izin->adalahAdmin(2, $this->o));
    }

    public function testTidakBisaDiundangDuaKaliAtauBilaSudahAnggota(): void
    {
        $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
        try {
            $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
            self::fail('undangan kedua harus ditolak');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('belum menjawab', $e->getMessage());
        }
        try {
            $this->undangan->undang($this->o, $this->akun(1), 'a@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
            self::fail('anggota tidak diundang lagi');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('sudah menjadi anggota', $e->getMessage());
        }

        // Anggota yang ditangguhkan diaktifkan lagi, bukan diundang ulang.
        $this->kelola->tambahAnggota($this->o, 3, K::PERAN_ANGGOTA, 1);
        $this->kelola->tangguhkan($this->o, 3, '', 1);
        try {
            $this->undangan->undang($this->o, $this->akun(3), 'c@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
            self::fail('anggota yang ditangguhkan tidak diundang lagi');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('ditangguhkan', $e->getMessage());
        }

        foreach ([['pemilik', []], [K::PERAN_ANGGOTA, ['kabel.tidak_ada']]] as [$peran, $modul]) {
            try {
                $this->undangan->undang($this->o, $this->akun(4), 'd@contoh.test', $peran, $modul, null, 1);
                self::fail('peran tidak dikenal harus ditolak');
            } catch (GagalOrganisasi $e) {
                self::assertStringContainsString('tidak dikenal', $e->getMessage());
            }
        }
        self::assertNull($this->user->peran(4, self::LINGKUP), 'undangan yang ditolak aturan tidak memberi akses website');
    }

    public function testHanyaYangDiundangBisaMenjawab(): void
    {
        $u = $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
        foreach ([fn () => $this->undangan->terima($u['kode'], 3), fn () => $this->undangan->tolak($u['kode'], 3), fn () => $this->undangan->terima('tidak-sah', 2)] as $aksi) {
            try {
                $aksi();
                self::fail('orang lain tidak boleh menjawab undangan ini');
            } catch (GagalOrganisasi) {
            }
        }
        self::assertSame(U::MENUNGGU, $this->undangan->satu($u['kode'])['status']);

        // Undangan organisasi lain tidak bisa dibatalkan dari organisasi ini.
        $lain = $this->kelola->buat(self::LINGKUP, 'PT Lain', '', '', 3, 3);
        try {
            $this->undangan->batalkan($lain, $u['kode'], 3);
            self::fail('undangan organisasi lain tidak boleh dibatalkan');
        } catch (GagalOrganisasi) {
        }

        // Organisasi nonaktif: undangannya tidak tampil dan tidak bisa diterima.
        $this->kelola->aturAktif($this->o, false, 1);
        self::assertSame([], $this->undangan->untukUser(2, self::LINGKUP));
        $this->expectException(GagalOrganisasi::class);
        $this->undangan->terima($u['kode'], 2);
    }

    public function testBatalkan(): void
    {
        $u = $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
        $this->undangan->batalkan($this->o, $u['kode'], 1);

        self::assertSame(U::DIBATALKAN, $this->undangan->satu($u['kode'])['status']);
        self::assertSame([], $this->undangan->untukUser(2, self::LINGKUP));
        self::assertSame([], $this->undangan->untukOrganisasi($this->o->id));
        self::assertSame(K::BATAL_UNDANGAN, $this->peristiwa($this->o->id)[0]);
        try {
            $this->undangan->terima($u['kode'], 2);
            self::fail('undangan yang dibatalkan tidak bisa diterima');
        } catch (GagalOrganisasi) {
        }
        $this->expectException(GagalOrganisasi::class);
        $this->undangan->kirimUlang($this->o, $u['kode'], 1);
    }

    public function testKedaluwarsaLaluDikirimUlang(): void
    {
        $u = $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, ['kabel.pemantau'], null, 1);

        $this->jam('+13 days');
        self::assertCount(1, $this->undangan->untukUser(2, self::LINGKUP), 'hari ke-13 masih bisa dijawab');

        $this->jam('+2 days');
        self::assertSame([], $this->undangan->untukUser(2, self::LINGKUP));
        self::assertSame(U::KEDALUWARSA, $this->undangan->satu($u['kode'])['status']);
        self::assertSame(K::UNDANGAN_LEWAT, $this->peristiwa($this->o->id)[0]);
        self::assertNull($this->kelola->riwayat($this->o->id)[0]['pelaku'], 'kedaluwarsa terjadi sendiri');
        try {
            $this->undangan->terima($u['kode'], 2);
            self::fail('undangan kedaluwarsa tidak bisa diterima');
        } catch (GagalOrganisasi) {
        }

        // Admin masih melihatnya dan bisa mengirim ulang: masa menunggu mulai lagi.
        $daftar = $this->undangan->untukOrganisasi($this->o->id);
        self::assertSame([U::KEDALUWARSA], array_column($daftar, 'status'));
        $ulang = $this->undangan->kirimUlang($this->o, $u['kode'], 1);
        self::assertSame(U::MENUNGGU, $ulang['status']);
        self::assertSame($this->kini->modify('+14 days')->format('Y-m-d H:i:s'), $ulang['kedaluwarsa_pada']);
        self::assertSame(K::UNDANG_ULANG, $this->peristiwa($this->o->id)[0]);

        $this->undangan->terima($u['kode'], 2);
        $this->jam('+1 second');
        self::assertTrue($this->izin->boleh(2, $this->o, 'kabel.aset.lihat'));

        // Undangan kedaluwarsa yang sudah lama tidak ditampilkan lagi ke admin.
        $lama = $this->undangan->undang($this->o, $this->akun(3), 'c@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
        $this->jam('+50 days');
        self::assertSame([], $this->undangan->untukOrganisasi($this->o->id));
        self::assertSame(U::KEDALUWARSA, $this->undangan->satu($lama['kode'])['status']);
    }

    public function testMasaBerlakuYangDitawarkanSudahLewat(): void
    {
        $u = $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], '2026-12-16', 1);
        $this->jam('2026-12-17 03:00:00');
        try {
            $this->undangan->terima($u['kode'], 2);
            self::fail('keanggotaan yang ditawarkan sudah berakhir');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('sudah lewat', $e->getMessage());
        }
        self::assertNull($this->kelola->keanggotaan($this->o->id, 2));
        try {
            $this->undangan->kirimUlang($this->o, $u['kode'], 1);
            self::fail('kirim ulang dengan tanggal lama harus ditolak');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('undang lagi', $e->getMessage());
        }

        $this->expectException(GagalOrganisasi::class);
        $this->undangan->undang($this->o, $this->akun(3), 'c@contoh.test', K::PERAN_ANGGOTA, [], '2026-12-01', 1);
    }

    public function testEmailBelumTerdaftarDibuatkanAkun(): void
    {
        $sebelum = count($this->user->semuaAkun());
        $hasil   = $this->undangan->undangAkunBaru($this->o, 'baru@contoh.test', 'Orang Baru', 'sandi-sementara-acak', K::PERAN_ANGGOTA, ['kabel.teknisi'], null, 1);
        $baru    = $hasil['user'];

        self::assertSame('baru@contoh.test', $baru->email);
        self::assertTrue($hasil['undangan']['akun_baru']);
        self::assertTrue($this->undangan->belumPernahMasuk($baru->id));
        self::assertSame(DaftarUser::PERAN_ANGGOTA, $this->user->peran($baru->id, self::LINGKUP));
        self::assertNull($this->kelola->keanggotaan($this->o->id, $baru->id), 'tetap harus menerima undangannya');
        self::assertCount($sebelum + 1, $this->user->semuaAkun());

        // Undangan yang ditolak aturan tidak meninggalkan akun.
        try {
            $this->undangan->undangAkunBaru($this->o, 'gagal@contoh.test', 'Gagal', 'sandi-sementara-acak', K::PERAN_ANGGOTA, ['kabel.tidak_ada'], null, 1);
            self::fail('peran tidak dikenal harus ditolak');
        } catch (GagalOrganisasi) {
        }
        self::assertNull($this->user->cariEmail('gagal@contoh.test'));
        self::assertCount($sebelum + 1, $this->user->semuaAkun());
    }

    public function testBatasanDomainEmailWebsite(): void
    {
        $this->susun(new BatasanDomain(['kantor.test']));
        try {
            $this->undangan->undang($this->o, $this->akun(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
            self::fail('email di luar domain website harus ditolak');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('kantor.test', $e->getMessage());
        }
        self::assertNull($this->user->peran(2, self::LINGKUP));
        self::assertSame([], $this->undangan->untukOrganisasi($this->o->id), 'undangannya tidak jadi dibuat');
        try {
            $this->undangan->undangAkunBaru($this->o, 'x@contoh.test', 'X', 'sandi-sementara-acak', K::PERAN_ANGGOTA, [], null, 1);
            self::fail('akun baru di luar domain website harus ditolak');
        } catch (GagalOrganisasi) {
        }
        self::assertNull($this->user->cariEmail('x@contoh.test'));

        // Akun yang sudah punya akses ke website ini tidak diperiksa lagi domainnya.
        $this->user->tambahAkses(3, self::LINGKUP, DaftarUser::PERAN_ANGGOTA);
        self::assertSame(U::MENUNGGU, $this->undangan->undang($this->o, $this->akun(3), 'c@contoh.test', K::PERAN_ANGGOTA, [], null, 1)['status']);
    }
}
