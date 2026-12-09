<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\User\Sesi;

/**
 * Organisasi yang sedang dipakai user (dipilih di halaman Organisasi atau pemilih di navbar modul), disimpan di session.
 *
 * Bila pilihan tersimpan sudah tidak berlaku (organisasi dinonaktifkan atau user dikeluarkan), organisasi pertama
 * miliknya yang dipakai. User tanpa organisasi mendapat null.
 */
final class OrganisasiAktif
{
    public const SESI = 'organisasi.aktif';

    public function __construct(private readonly KelolaOrganisasi $kelola)
    {
    }

    /** @return array{organisasi: Organisasi, peran: string}|null */
    public function untuk(Sesi $sesi, int $userId, string $lingkup): ?array
    {
        $milik = $this->kelola->untukUser($userId, $lingkup);
        if ($milik === []) {
            return null;
        }

        $kode = $sesi->ambil(self::SESI);
        foreach ($milik as $m) {
            if ($m['organisasi']->kode === $kode) {
                return $m;
            }
        }

        return $milik[0];
    }

    /** Memilih organisasi aktif; false bila user bukan anggota aktif organisasi itu. */
    public function pilih(Sesi $sesi, int $userId, string $lingkup, string $kode): bool
    {
        foreach ($this->kelola->untukUser($userId, $lingkup) as $m) {
            if ($m['organisasi']->kode === $kode) {
                $sesi->simpan(self::SESI, $kode);

                return true;
            }
        }

        return false;
    }
}
