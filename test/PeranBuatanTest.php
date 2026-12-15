<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Organisasi\DaftarIzin;
use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\KelolaPeran;
use AdeMS\Dapur\Organisasi\NamaTabel;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\PenjagaIzinOrganisasi;
use AdeMS\Dapur\Organisasi\PetaAkses;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Diactoros\ServerRequest;

final class PeranBuatanTest extends Basis
{
    private const IZIN = [
        'izin'  => [
            'kabel.aset.lihat' => 'Melihat aset',
            'kabel.aset.ubah'  => ['label' => 'Ubah', 'keterangan' => 'Mengubah aset', 'butuh' => ['kabel.aset.lihat']],
            'kabel.aset.hapus' => ['label' => 'Hapus', 'keterangan' => 'Menghapus aset', 'butuh' => ['kabel.aset.ubah']],
        ],
        'peran' => ['kabel.pengamat' => ['label' => 'Pengamat', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat']]],
    ];

    private KelolaPeran $peran;
    private Organisasi $o;

    protected function susun(?\AdeMS\Dapur\User\BatasanDomain $domain = null): void
    {
        parent::susun($domain);
        $this->pakai(self::IZIN);
    }

    /** @param array<string, mixed> $config */
    private function pakai(array $config): void
    {
        $this->kelola   = new K($this->db, new NamaTabel('uji_'), new DaftarIzin($config), new DateTimeZone('Asia/Jakarta'), fn () => $this->kini);
        $this->izin     = new \AdeMS\Dapur\Organisasi\Izin($this->kelola);
        $this->undangan = new \AdeMS\Dapur\Organisasi\KelolaUndangan($this->db, new NamaTabel('uji_'), $this->kelola, $this->user, null, new \AdeMS\Dapur\User\BatasanDomain());
        $this->peran    = new KelolaPeran($this->db, new NamaTabel('uji_'), $this->kelola);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->o = $this->kelola->buat(self::LINGKUP, 'PT Satu', '', '', 1, null);
        $this->kelola->tambahAnggota($this->o, 2, K::PERAN_ANGGOTA, 1);
    }

    /** @return list<string> izin user 2, dihitung seperti di permintaan baru */
    private function izinB(): array
    {
        return (new \AdeMS\Dapur\Organisasi\Izin($this->kelola))->izinUser(2, $this->o);
    }

    public function testPeranBuatanMemberiHakDanPerubahannyaLangsungBerlaku(): void
    {
        $kode  = $this->peran->simpan($this->o, null, 'Teknisi', 'Lapangan', ['kabel.aset.ubah'], 1);
        $nama  = DaftarIzin::BUATAN . $kode;
        self::assertSame(['kabel.aset.lihat', 'kabel.aset.ubah'], $this->peran->satu($this->o, $kode)['izin'], 'Izin yang dibutuhkan ikut.');

        self::assertSame([], $this->izinB());
        $this->kelola->aturPeranModul($this->o, 2, [$nama], 1);
        self::assertSame(['kabel.aset.lihat', 'kabel.aset.ubah'], $this->izinB());
        self::assertSame('Teknisi', $this->kelola->riwayat($this->o->id)[0]['keterangan'], 'Riwayat memakai nama, bukan kode.');

        $this->peran->simpan($this->o, $kode, 'Teknisi', 'Lapangan', ['kabel.aset.lihat'], 1);
        self::assertSame(['kabel.aset.lihat'], $this->izinB(), 'Izin yang dicabut langsung hilang.');
        self::assertStringContainsString('dicabut: Ubah', $this->kelola->riwayat($this->o->id)[0]['keterangan']);

        $asal = PetaAkses::susun($this->kelola->daftarIzin($this->o->id), $this->kelola->anggota($this->o->id))[1]['izin'];
        self::assertSame(['kabel.aset.lihat' => [$nama]], $asal);
        self::assertSame('Teknisi', PetaAkses::uraianAsal($this->kelola->daftarIzin($this->o->id), [$nama]));
    }

    public function testMasaBerlakuPeranBuatan(): void
    {
        $nama = DaftarIzin::BUATAN . $this->peran->simpan($this->o, null, 'Teknisi', '', ['kabel.aset.ubah'], 1);
        $this->kelola->aturPeranModul($this->o, 2, [$nama], 1, '', [$nama => '2026-12-16']);
        self::assertCount(2, $this->izinB());
        self::assertSame($nama, $this->kelola->akanBerakhir(2, self::LINGKUP)[0]['peran']);
        $this->kini = $this->kini->modify('+4 days');
        self::assertSame([], $this->izinB());
    }

    public function testPeranOrganisasiLainDitolak(): void
    {
        $lain = $this->kelola->buat(self::LINGKUP, 'PT Dua', '', '', 3, null);
        $nama = DaftarIzin::BUATAN . $this->peran->simpan($lain, null, 'Teknisi', '', ['kabel.aset.hapus'], 3);
        // Tercatat paksa di database pun tidak memberi hak.
        $this->db->query('INSERT INTO uji_organisasi_peran (anggota_id, peran) SELECT id, ? FROM uji_organisasi_anggota WHERE organisasi_id = ? AND user_id = 2', [$nama, $this->o->id]);
        self::assertSame([], $this->izinB());
        self::assertNull($this->peran->satu($this->o, substr($nama, 7)));

        foreach ([
            fn () => $this->kelola->aturPeranModul($this->o, 2, [$nama, 'kabel.pengamat'], 1),
            fn () => $this->undangan->undang($this->o, $this->user->cariId(4), 'd@contoh.test', K::PERAN_ANGGOTA, [$nama], null, 1),
            fn () => $this->peran->simpan($this->o, substr($nama, 7), 'Bajak', '', ['kabel.aset.hapus'], 1),
            fn () => $this->peran->hapus($this->o, substr($nama, 7), 1),
        ] as $i => $coba) {
            try {
                $coba();
                self::fail("Percobaan {$i} seharusnya ditolak.");
            } catch (GagalOrganisasi) {
            }
        }
        self::assertSame('Teknisi', $this->peran->satu($lain, substr($nama, 7))['nama']);
    }

    public function testUndanganMembawaPeranBuatan(): void
    {
        $kode = $this->peran->simpan($this->o, null, 'Teknisi', '', ['kabel.aset.ubah'], 1);
        $u    = $this->undangan->undang($this->o, $this->user->cariId(4), 'd@contoh.test', K::PERAN_ANGGOTA, [DaftarIzin::BUATAN . $kode], null, 1);
        self::assertSame(['Nama D'], $this->peran->satu($this->o, $kode)['undangan']);
        try {
            $this->peran->hapus($this->o, $kode, 1);
            self::fail('Masih ditawarkan di undangan.');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('Nama D (undangan)', $e->getMessage());
        }
        $this->undangan->terima($u['kode'], 4);
        self::assertTrue((new \AdeMS\Dapur\Organisasi\Izin($this->kelola))->boleh(4, $this->o, 'kabel.aset.ubah'));
        self::assertSame(['Nama D'], $this->peran->satu($this->o, $kode)['anggota']);
    }

    public function testHapusHanyaBilaTidakDipakai(): void
    {
        $kode = $this->peran->simpan($this->o, null, 'Teknisi', '', ['kabel.aset.lihat'], 1);
        $this->kelola->aturPeranModul($this->o, 2, [DaftarIzin::BUATAN . $kode], 1);
        try {
            $this->peran->hapus($this->o, $kode, 1);
            self::fail('Masih dipakai.');
        } catch (GagalOrganisasi $e) {
            self::assertStringContainsString('Nama B', $e->getMessage());
        }
        $this->kelola->aturPeranModul($this->o, 2, [], 1);
        $this->peran->hapus($this->o, $kode, 1);
        self::assertSame([], $this->peran->daftar($this->o));
    }

    public function testPemeriksaanIsian(): void
    {
        $this->peran->simpan($this->o, null, 'Teknisi', '', ['kabel.aset.lihat'], 1);
        foreach ([['teknisi', ['kabel.aset.lihat']], ['', ['kabel.aset.lihat']], ['Kosong', []], ['Asing', ['kabel.tidak.ada']], [str_repeat('x', 61), ['kabel.aset.lihat']]] as [$nama, $izin]) {
            try {
                $this->peran->simpan($this->o, null, $nama, '', $izin, 1);
                self::fail("\"{$nama}\" seharusnya ditolak.");
            } catch (GagalOrganisasi) {
            }
        }
        self::assertCount(1, $this->peran->daftar($this->o));
    }

    public function testIzinBaruDariModulDitandaiTetapiTidakMasuk(): void
    {
        $kode = $this->peran->simpan($this->o, null, 'Teknisi', '', ['kabel.aset.lihat'], 1);
        $baru = self::IZIN;
        $baru['izin']['kabel.core.lihat'] = 'Melihat core';
        $this->pakai($baru);
        $p = $this->peran->satu($this->o, $kode);
        self::assertSame(['kabel.core.lihat'], $p['izin_baru']);
        self::assertSame(['kabel.aset.lihat'], $p['izin']);
        $this->peran->simpan($this->o, $kode, 'Teknisi', '', ['kabel.aset.lihat'], 1);
        self::assertSame([], $this->peran->satu($this->o, $kode)['izin_baru']);
    }

    public function testPenjagaIzinMemakaiOrganisasiAktif(): void
    {
        $lain = $this->kelola->buat(self::LINGKUP, 'PT Dua', '', '', 2, null);
        $sesi = new SesiUji();
        $baru = fn (): PenjagaIzinOrganisasi => new PenjagaIzinOrganisasi($this->kelola, new \AdeMS\Dapur\Organisasi\Izin($this->kelola), new OrganisasiAktif($this->kelola), self::LINGKUP);
        $r    = (new ServerRequest())->withAttribute(User::class, $this->user->cariId(2))->withAttribute(Sesi::class, $sesi);

        $sesi->simpan(OrganisasiAktif::SESI, $this->o->kode);
        self::assertFalse($baru()->boleh($r, 'kabel.aset.ubah'), 'Anggota tanpa peran di PT Satu.');
        $sesi->simpan(OrganisasiAktif::SESI, $lain->kode);
        self::assertTrue($baru()->boleh($r, 'kabel.aset.ubah'), 'Admin Organisasi di PT Dua.');
        self::assertFalse($baru()->boleh($r, 'kabel.tidak.ada'));
        self::assertFalse($baru()->boleh($r->withAttribute(User::class, $this->user->cariId(4)), 'kabel.aset.lihat'), 'Tanpa organisasi.');
        self::assertFalse($baru()->boleh(new ServerRequest(), 'kabel.aset.lihat'), 'Belum masuk.');
    }

    public function testSebelumTabelDipasang(): void
    {
        $this->db->query('DROP TABLE uji_organisasi_peran_izin', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        $this->pakai(self::IZIN);
        self::assertFalse($this->peran->tersedia());
        self::assertSame([], $this->peran->daftar($this->o));
        $this->kelola->aturPeranModul($this->o, 2, ['kabel.pengamat'], 1);
        self::assertSame(['kabel.aset.lihat'], $this->izinB(), 'Peran bawaan tetap berjalan.');
        $this->expectException(GagalOrganisasi::class);
        $this->peran->simpan($this->o, null, 'Teknisi', '', ['kabel.aset.lihat'], 1);
    }
}
