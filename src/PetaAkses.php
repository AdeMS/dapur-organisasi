<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

/**
 * "Siapa boleh apa": izin tiap anggota beserta ASALNYA, yaitu dari mana hak itu didapat (admin organisasi, atau peran
 * modul tertentu). Dihitung dari daftar anggota dan daftar izin, tanpa kueri tambahan.
 *
 * Anggota yang keanggotaannya tidak berlaku (ditangguhkan atau sudah berakhir) tidak punya izin apa pun; peran modul
 * yang sudah berakhir tidak dihitung.
 */
final class PetaAkses
{
    /** Asal izin seorang admin organisasi (selain itu asalnya nama peran modul). */
    public const ASAL_ADMIN = 'admin';

    /**
     * @param list<array<string, mixed>> $anggota hasil KelolaOrganisasi::anggota()
     * @return list<array<string, mixed>> anggota yang sama ditambah 'izin': izin => daftar asal
     */
    public static function susun(DaftarIzin $daftar, array $anggota): array
    {
        return array_map(static function (array $a) use ($daftar): array {
            $izin = [];
            if (($a['berlaku'] ?? false) === true) {
                if (($a['peran'] ?? '') === KelolaOrganisasi::PERAN_ADMIN) {
                    $izin = array_fill_keys(array_keys($daftar->izin), [self::ASAL_ADMIN]);
                } else {
                    foreach ((array) ($a['peran_modul'] ?? []) as $peran) {
                        foreach ($daftar->peran[$peran]['izin'] ?? [] as $i) {
                            $izin[$i][] = $peran;
                        }
                    }
                }
            }

            return $a + ['izin' => $izin];
        }, $anggota);
    }

    /**
     * Anggota yang memiliki satu izin.
     *
     * @param list<array<string, mixed>> $susunan hasil susun()
     * @return list<array<string, mixed>>
     */
    public static function pemilik(array $susunan, string $izin): array
    {
        return array_values(array_filter($susunan, static fn (array $a): bool => isset($a['izin'][$izin])));
    }

    /**
     * Asal izin dalam kata-kata, mis. "Admin organisasi" atau "Kabel: Pengelola aset, Kabel: Pengamat".
     *
     * @param list<string> $asal
     */
    public static function uraianAsal(DaftarIzin $daftar, array $asal): string
    {
        return implode(', ', array_map(
            static fn (string $a): string => $a === self::ASAL_ADMIN ? 'Admin organisasi' : $daftar->labelPeran($a),
            $asal,
        ));
    }
}
