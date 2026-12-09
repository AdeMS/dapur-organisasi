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
    /** Tabel akun dari adems/dapur-user. */
    public readonly string $user;

    public function __construct(public readonly string $awalan = '')
    {
        $this->organisasi = $awalan . 'organisasi';
        $this->anggota    = $awalan . 'organisasi_anggota';
        $this->peran      = $awalan . 'organisasi_peran';
        $this->riwayat    = $awalan . 'organisasi_riwayat';
        $this->user       = $awalan . 'user';
    }
}
