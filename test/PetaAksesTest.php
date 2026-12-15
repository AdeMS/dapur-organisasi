<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\PetaAkses;

/** "Siapa boleh apa": izin tiap anggota beserta asalnya. */
final class PetaAksesTest extends Basis
{
    public function testIzinDanAsalnya(): void
    {
        $o = $this->kelola->buat(self::LINGKUP, 'PT Contoh', '', '', 1, 1);                                       // a = admin
        $this->kelola->tambahAnggota($o, 2, K::PERAN_ANGGOTA, 1, '', null, ['kabel.teknisi', 'kabel.pemantau']);  // b = dua peran
        $this->kelola->tambahAnggota($o, 3, K::PERAN_ANGGOTA, 1, '', null, ['uang.pembaca']);                     // c = modul lain
        $this->kelola->tambahAnggota($o, 4, K::PERAN_ANGGOTA, 1, '', null, ['kabel.teknisi']);                    // d = ditangguhkan
        $this->kelola->tangguhkan($o, 4, '', 1);

        $daftar  = $this->kelola->daftarIzin();
        $susunan = PetaAkses::susun($daftar, $this->kelola->anggota($o->id));
        $per     = array_column($susunan, 'izin', 'user_id');

        self::assertSame([PetaAkses::ASAL_ADMIN], $per[1]['kabel.aset.setujui'], 'admin punya semua izin');
        self::assertCount(4, $per[1]);
        self::assertSame(['kabel.pemantau', 'kabel.teknisi'], $per[2]['kabel.aset.lihat'], 'izin yang sama dari dua peran');
        self::assertSame(['kabel.teknisi'], $per[2]['kabel.aset.ajukan']);
        self::assertArrayNotHasKey('kabel.aset.setujui', $per[2]);
        self::assertSame(['uang.buku.lihat'], array_keys($per[3]));
        self::assertSame([], $per[4], 'anggota yang ditangguhkan tidak punya izin apa pun');

        self::assertSame([1, 2], array_column(PetaAkses::pemilik($susunan, 'kabel.aset.ajukan'), 'user_id'));
        self::assertSame([1], array_column(PetaAkses::pemilik($susunan, 'kabel.aset.setujui'), 'user_id'));
        self::assertSame('Admin organisasi', PetaAkses::uraianAsal($daftar, $per[1]['kabel.aset.lihat']));
        self::assertSame('Kabel: Pemantau, Kabel: Teknisi', PetaAkses::uraianAsal($daftar, $per[2]['kabel.aset.lihat']));

        // Peran yang sudah berakhir tidak memberi izin lagi.
        $this->kelola->aturPeranModul($o, 2, ['kabel.teknisi', 'kabel.pemantau'], 1, '', ['kabel.teknisi' => '2026-12-15']);
        $this->jam('2026-12-16 03:00:00');
        $per = array_column(PetaAkses::susun($daftar, $this->kelola->anggota($o->id)), 'izin', 'user_id');
        self::assertSame(['kabel.aset.lihat' => ['kabel.pemantau']], $per[2]);
    }

    public function testIzinPerModulDanLabel(): void
    {
        $daftar = $this->kelola->daftarIzin();
        $modul  = $daftar->izinPerModul();

        self::assertSame(['kabel', 'uang'], array_keys($modul));
        self::assertSame('Kabel', $modul['kabel']['label'], 'label modul dari peran berawalan sama');
        self::assertSame('Uang', $modul['uang']['label'], 'tanpa label di peran: awalan dengan huruf besar');
        self::assertSame(['kabel.aset.lihat', 'kabel.aset.ajukan', 'kabel.aset.setujui'], array_keys($modul['kabel']['izin']));

        // Izin boleh ditulis dengan label pendek untuk judul kolom.
        self::assertSame('Mengajukan perubahan', $daftar->izin['kabel.aset.ajukan']);
        self::assertSame('Ajukan', $daftar->labelIzin['kabel.aset.ajukan']);
        self::assertSame('Melihat aset', $daftar->labelIzin['kabel.aset.lihat'], 'tanpa label pendek: keterangannya');

        self::assertSame('Kabel: Teknisi', $daftar->labelPeran('kabel.teknisi'));
        self::assertSame('Pembaca', $daftar->labelPeran('uang.pembaca'));
        self::assertSame('kabel.lama', $daftar->labelPeran('kabel.lama'), 'peran yang tidak terdaftar lagi tampil apa adanya');
    }

    public function testEmailPilihanAnggotaTanpaAksesWebsite(): void
    {
        // Admin super tidak punya baris akses ke website; pilihan emailnya disimpan dapur-user di pengaturan akun.
        $o      = $this->kelola->buat(self::LINGKUP, 'PT Contoh', '', '', 1, 1);
        $utama  = $this->kelola->anggota($o->id)[0]['email'];
        $kantor = $this->user->email()->tambah(1, 'satu@kantor.test');
        $this->db->query('DELETE FROM uji_user_akses WHERE user_id = ? AND lingkup = ?', [1, self::LINGKUP]);
        $this->db->query('INSERT INTO uji_user_pengaturan (user_id, kunci, nilai) VALUES (?, ?, ?)', [1, 'user.email.' . self::LINGKUP, (string) $kantor]);

        self::assertSame('satu@kantor.test', $this->kelola->anggota($o->id)[0]['email']);

        // Nomor email milik akun lain diabaikan.
        $lain = $this->user->email()->id(2, $this->user->cariId(2)->email);
        $this->db->query('UPDATE uji_user_pengaturan SET nilai = ? WHERE user_id = ?', [(string) $lain, 1]);
        self::assertSame($utama, $this->kelola->anggota($o->id)[0]['email']);
    }
}
