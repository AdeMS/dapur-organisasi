<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

/**
 * Pemeriksaan izin di dalam organisasi, dipakai modul sebelum menampilkan atau mengubah data:
 *
 *     if (! $izin->boleh($user->id, $organisasi, 'kabel.aset.ajukan')) { ... 403 ... }
 *
 * Syaratnya: organisasi aktif dan keanggotaan user berlaku (belum dikeluarkan, tidak ditangguhkan, belum berakhir), lalu
 * admin organisasi boleh semua izin yang terdaftar, sedangkan anggota hanya izin dari peran modul yang diberikan
 * kepadanya dan belum berakhir. Hasil per user per organisasi disimpan selama satu permintaan.
 */
final class Izin
{
    /** @var array<string, list<string>> "<user>:<organisasi>" => izin */
    private array $simpanan = [];

    public function __construct(private readonly KelolaOrganisasi $kelola)
    {
    }

    public function boleh(int $userId, Organisasi $organisasi, string $izin): bool
    {
        return in_array($izin, $this->izinUser($userId, $organisasi), true);
    }

    /** @return list<string> */
    public function izinUser(int $userId, Organisasi $organisasi): array
    {
        $kunci = $userId . ':' . $organisasi->id;
        if (isset($this->simpanan[$kunci])) {
            return $this->simpanan[$kunci];
        }

        $hasil = [];
        $a     = $organisasi->aktif ? $this->kelola->keanggotaan($organisasi->id, $userId) : null;
        if ($a !== null && $a['berlaku']) {
            $hasil = $a['peran'] === KelolaOrganisasi::PERAN_ADMIN
                ? array_keys($this->kelola->daftarIzin()->izin)
                : $this->kelola->daftarIzinUntuk($organisasi->id, $a['peran_modul'])->izinDari($a['peran_modul']);
        }

        return $this->simpanan[$kunci] = $hasil;
    }

    public function adalahAdmin(int $userId, Organisasi $organisasi): bool
    {
        $a = $organisasi->aktif ? $this->kelola->keanggotaan($organisasi->id, $userId) : null;

        return $a !== null && $a['berlaku'] && $a['peran'] === KelolaOrganisasi::PERAN_ADMIN;
    }
}
