<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

/**
 * Apa yang boleh dilakukan satu user terhadap sebuah organisasi.
 *
 * - PENUH: Admin Organisasi, Admin Website, dan Admin Super. Hanya mereka yang mengangkat atau menurunkan Admin
 *   Organisasi dan menyusun peran buatan.
 * - Selain itu menurut izin 'organisasi.*' dari perannya, misalnya Staff Administrasi yang mengurus anggota tanpa kuasa
 *   penuh. Agar izin itu tidak bisa dipakai menaikkan hak:
 *   1. ia hanya bisa memberi atau mencabut peran yang SEMUA izinnya juga ia miliki;
 *   2. ia tidak bisa menyentuh Admin Organisasi, dan tidak bisa mengubah keanggotaannya sendiri.
 *
 * Kelas ini hanya menilai; perubahannya dikerjakan KelolaOrganisasi dan KelolaUndangan.
 */
final class Wewenang
{
    public const DATA_UBAH      = 'organisasi.data.ubah';
    public const ANGGOTA_KELOLA = 'organisasi.anggota.kelola';
    public const RIWAYAT_LIHAT  = 'organisasi.riwayat.lihat';
    /** Sengaja tidak masuk peran Staff Administrasi: memberi akses ke luar lebih peka daripada mengurus anggota. */
    public const HUBUNGAN_KELOLA = 'organisasi.hubungan.kelola';

    /** Peran bawaan modul ini. */
    public const STAFF = 'organisasi.staff';

    /** @param list<string> $izin izin user di organisasi ini (Izin::izinUser()) */
    public function __construct(
        private readonly int $userId,
        public readonly bool $penuh,
        private readonly array $izin,
        /** Daftar izin organisasi ini, beserta peran buatannya. */
        private readonly DaftarIzin $daftar,
    ) {
    }

    /** Mengubah nama, nama singkat, inisial, dan logo. */
    public function data(): bool
    {
        return $this->punya(self::DATA_UBAH);
    }

    /** Mengundang, mengeluarkan, menangguhkan, serta mengatur masa berlaku dan peran modul anggota. */
    public function anggota(): bool
    {
        return $this->punya(self::ANGGOTA_KELOLA);
    }

    /** Melihat riwayat dan "Siapa boleh apa". */
    public function riwayat(): bool
    {
        return $this->punya(self::RIWAYAT_LIHAT);
    }

    /** Memberi organisasi lain akses melihat data, dan menjawab akses yang diberikan organisasi lain. */
    public function hubungan(): bool
    {
        return $this->punya(self::HUBUNGAN_KELOLA);
    }

    /** Boleh memilih atau mencabut orang ini dari pemakai akses yang diterima: tidak untuk dirinya sendiri. */
    public function bolehPilihPemakai(int $userId): bool
    {
        return $this->penuh || ($this->hubungan() && $userId !== $this->userId);
    }

    /** Boleh memberi atau mencabut peran modul ini. */
    public function bolehPeran(string $peran): bool
    {
        return $this->penuh || array_diff($this->daftar->peran[$peran]['izin'] ?? [], $this->izin) === [];
    }

    /** @param list<string> $peran */
    public function bolehSemuaPeran(array $peran): bool
    {
        foreach ($peran as $p) {
            if (! $this->bolehPeran($p)) {
                return false;
            }
        }

        return true;
    }

    /** Boleh mengubah keanggotaan orang ini. */
    public function bolehSentuh(int $userId, string $peranDasar): bool
    {
        return $this->penuh || ($this->anggota() && $userId !== $this->userId && $peranDasar !== KelolaOrganisasi::PERAN_ADMIN);
    }

    /** @throws GagalOrganisasi */
    public function wajibSentuh(int $userId, string $peranDasar): void
    {
        if (! $this->bolehSentuh($userId, $peranDasar)) {
            throw new GagalOrganisasi($userId === $this->userId
                ? 'Anda tidak bisa mengubah keanggotaan Anda sendiri. Minta Admin Organisasi.'
                : 'Admin Organisasi hanya bisa diubah oleh Admin Organisasi lain.');
        }
    }

    /**
     * Memeriksa undangan atau peran yang akan diberikan.
     *
     * @param list<string> $peranModul
     * @throws GagalOrganisasi
     */
    public function wajibMemberi(string $peranDasar, array $peranModul): void
    {
        if ($this->penuh) {
            return;
        }
        if ($peranDasar === KelolaOrganisasi::PERAN_ADMIN) {
            throw new GagalOrganisasi('Hanya Admin Organisasi yang bisa mengangkat Admin Organisasi.');
        }
        foreach ($peranModul as $p) {
            if (! $this->bolehPeran($p)) {
                throw new GagalOrganisasi('Peran ' . $this->daftar->labelPeran($p) . ' berisi izin yang tidak Anda miliki, jadi hanya bisa diberikan oleh Admin Organisasi.');
            }
        }
    }

    /**
     * Susunan peran modul sesudah diubah user ini: peran di luar wewenangnya yang sudah dipegang anggota itu dibiarkan
     * apa adanya, beserta tanggalnya.
     *
     * @param array<string, array{berakhir: ?string, berlaku: bool}> $kini peran yang sekarang dipegang (peran_rinci)
     * @param list<string> $minta
     * @param array<string, ?string> $berakhir
     * @return array{0: list<string>, 1: array<string, ?string>} peran dan tanggal berakhirnya
     * @throws GagalOrganisasi bila meminta peran baru di luar wewenangnya
     */
    public function susunPeran(array $kini, array $minta, array $berakhir): array
    {
        if ($this->penuh) {
            return [$minta, $berakhir];
        }
        $tetap = array_filter($kini, fn (string $p): bool => ! $this->bolehPeran($p), ARRAY_FILTER_USE_KEY);
        $minta = array_values(array_filter($minta, static fn (string $p): bool => ! isset($tetap[$p])));
        $this->wajibMemberi(KelolaOrganisasi::PERAN_ANGGOTA, $minta);

        return [[...$minta, ...array_keys($tetap)], array_map(static fn (array $r): ?string => $r['berakhir'], $tetap) + $berakhir];
    }

    private function punya(string $izin): bool
    {
        return $this->penuh || in_array($izin, $this->izin, true);
    }
}
