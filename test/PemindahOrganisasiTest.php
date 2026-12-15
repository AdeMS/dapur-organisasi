<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\PemindahOrganisasi;
use AdeMS\Dapur\User\GabungAkun;
use AdeMS\Dapur\User\NamaTabel as NamaTabelUser;

/** Akun b (2) digabungkan ke akun a (1). */
final class PemindahOrganisasiTest extends Basis
{
    private function gabung(): void
    {
        $g = new GabungAkun($this->db, $this->user, new NamaTabelUser('uji_'), pemindah: [new PemindahOrganisasi()]);
        $a = $this->user->cariId(1);
        $b = $this->user->cariId(2);
        self::assertNull($g->alasanDitolak($a, $b, false));
        $g->gabung($a, $b);
        self::assertNull($this->user->cariId(2));
        $this->susun();
    }

    private function org(string $nama, int $admin): Organisasi
    {
        return $this->kelola->buat(self::LINGKUP, $nama, '', '', $admin, null);
    }

    public function testKeanggotaanPindahApaAdanya(): void
    {
        $o = $this->org('Satu', 2);
        $l = $this->org('Dua', 3);
        $this->kelola->tambahAnggota($l, 2, K::PERAN_ANGGOTA, 3, '', '2027-01-31', ['kabel.teknisi']);
        $this->gabung();

        self::assertSame(K::PERAN_ADMIN, $this->kelola->keanggotaan($o->id, 1)['peran']);
        self::assertSame(1, $this->kelola->jumlahAdmin($o->id));
        $x = $this->kelola->keanggotaan($l->id, 1);
        self::assertSame('2027-01-31', $x['berakhir']);
        self::assertSame(['kabel.teknisi'], array_keys($x['peran_rinci']));
        self::assertSame(K::GABUNG_AKUN, $this->kelola->riwayat($l->id)[0]['peristiwa']);
    }

    public function testKeduanyaAnggota(): void
    {
        $o = $this->org('Satu', 3);
        $this->kelola->tambahAnggota($o, 1, K::PERAN_ADMIN, 3);
        $this->kelola->aturPeranModul($o, 1, ['kabel.teknisi'], 3, '', ['kabel.teknisi' => '2027-05-01']);
        $this->kelola->tambahAnggota($o, 2, K::PERAN_ANGGOTA, 3, '', '2027-02-01');
        $this->kelola->aturPeranModul($o, 2, ['kabel.teknisi', 'uang.pembaca'], 3, '', ['kabel.teknisi' => '2027-03-01']);
        $this->kelola->tangguhkan($o, 2, 'cuti', 3);
        $this->gabung();

        $x = $this->kelola->keanggotaan($o->id, 1);
        self::assertSame(K::PERAN_ANGGOTA, $x['peran'], 'Peran lebih rendah.');
        self::assertSame('2027-02-01', $x['berakhir']);
        self::assertSame(K::STATUS_TANGGUH, $x['status'], 'Penangguhan tidak bisa dihindari dengan menggabungkan akun.');
        self::assertSame(['kabel.teknisi', 'uang.pembaca'], array_keys($x['peran_rinci']));
        self::assertSame('2027-03-01', $x['peran_rinci']['kabel.teknisi']['berakhir']);
        self::assertCount(2, $this->kelola->anggota($o->id));
    }

    public function testAdminTetapTerakhirDipertahankan(): void
    {
        $o = $this->org('Satu', 2);
        $this->kelola->tambahAnggota($o, 1, K::PERAN_ANGGOTA, 2, '', '2027-02-01');
        $this->gabung();

        self::assertSame(1, $this->kelola->jumlahAdmin($o->id));
        self::assertNull($this->kelola->keanggotaan($o->id, 1)['berakhir']);
    }

    public function testKeanggotaanYangSudahDikeluarkanTidakDihitung(): void
    {
        $o = $this->org('Satu', 3);
        $this->kelola->tambahAnggota($o, 1, K::PERAN_ANGGOTA, 3);
        $this->kelola->keluarkan($o, 1, 3);
        $this->kelola->tambahAnggota($o, 2, K::PERAN_ADMIN, 3);
        $this->gabung();

        $x = $this->kelola->keanggotaan($o->id, 1);
        self::assertTrue($x['berlaku']);
        self::assertSame(K::PERAN_ADMIN, $x['peran']);
    }

    public function testUndangan(): void
    {
        $o = $this->org('Satu', 3);
        $l = $this->org('Dua', 3);
        $this->kelola->tambahAnggota($l, 1, K::PERAN_ANGGOTA, 3);
        foreach ([$o, $l] as $x) {
            $this->undangan->undang($x, $this->user->cariId(2), 'b@contoh.test', K::PERAN_ANGGOTA, [], null, 3);
        }
        $this->gabung();

        self::assertCount(1, $this->undangan->untukUser(1, self::LINGKUP), 'Undangan ke organisasi yang sudah diikuti A ditutup.');
        $status = array_column($this->db->query('SELECT organisasi_id, status FROM uji_organisasi_undangan', [])->toArray(), 'status', 'organisasi_id');
        self::assertSame([$o->id => KelolaUndangan::MENUNGGU, $l->id => KelolaUndangan::DIBATALKAN], $status);
    }
}
