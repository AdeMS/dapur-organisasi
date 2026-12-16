<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

/** Nama tabel organisasi, dengan awalan yang sama dengan tabel Dapur lain ('database' => ['awalan_tabel']). */
final class NamaTabel
{
    public readonly string $organisasi;
    public readonly string $anggota;
    public readonly string $peran;
    public readonly string $riwayat;
    /** Peran yang disusun sendiri oleh organisasi, dan izin-izinnya. */
    public readonly string $peranBuatan;
    public readonly string $peranIzin;
    public readonly string $undangan;
    /** Akses yang diberikan satu organisasi ke organisasi lain, dan orang di pihak penerima yang boleh memakainya. */
    public readonly string $hubungan;
    public readonly string $hubunganAnggota;
    /** Tabel akun dari adems/dapur-user, beserta akses per website dan email-emailnya. */
    public readonly string $user;
    public readonly string $userAkses;
    public readonly string $userEmail;
    public readonly string $userPengaturan;

    public function __construct(public readonly string $awalan = '')
    {
        $this->organisasi = $awalan . 'organisasi';
        $this->anggota    = $awalan . 'organisasi_anggota';
        $this->peran      = $awalan . 'organisasi_peran';
        $this->peranBuatan = $awalan . 'organisasi_peran_buatan';
        $this->peranIzin  = $awalan . 'organisasi_peran_izin';
        $this->riwayat    = $awalan . 'organisasi_riwayat';
        $this->undangan   = $awalan . 'organisasi_undangan';
        $this->hubungan   = $awalan . 'organisasi_hubungan';
        $this->hubunganAnggota = $awalan . 'organisasi_hubungan_anggota';
        $this->user       = $awalan . 'user';
        $this->userAkses  = $awalan . 'user_akses';
        $this->userEmail  = $awalan . 'user_email';
        $this->userPengaturan = $awalan . 'user_pengaturan';
    }
}
