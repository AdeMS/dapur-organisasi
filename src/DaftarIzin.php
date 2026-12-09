<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use InvalidArgumentException;

/**
 * Izin dan peran yang didaftarkan modul lewat konfigurasi:
 *
 *     'organisasi' => [
 *         'izin'  => [
 *             'kabel.aset.lihat'  => 'Melihat aset',
 *             'kabel.aset.ajukan' => 'Mengajukan perubahan aset',
 *         ],
 *         'peran' => [
 *             'kabel.teknisi' => ['label' => 'Teknisi', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat', 'kabel.aset.ajukan']],
 *         ],
 *     ],
 *
 * Nama izin dan peran memakai awalan nama modul (huruf kecil, dipisah titik). Admin organisasi memiliki semua izin,
 * jadi peran modul hanya perlu diberikan kepada anggota biasa. Arti peran ada di kode modul, sehingga memperbaiki
 * daftar izin sebuah peran cukup dengan memperbarui modul (tanpa mengubah database).
 */
final class DaftarIzin
{
    private const POLA = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/';

    /** @var array<string, string> izin => keterangan */
    public readonly array $izin;

    /** @var array<string, array{label: string, modul: string, izin: list<string>, keterangan: string}> */
    public readonly array $peran;

    /** @param array<mixed> $config isi kunci 'organisasi' */
    public function __construct(array $config = [])
    {
        $izin = [];
        foreach ((array) ($config['izin'] ?? []) as $nama => $label) {
            if (! is_string($nama) || preg_match(self::POLA, $nama) !== 1 || ! is_string($label)) {
                throw new InvalidArgumentException('Izin organisasi tidak sah: ' . var_export($nama, true));
            }
            $izin[$nama] = $label;
        }

        $peran = [];
        foreach ((array) ($config['peran'] ?? []) as $nama => $p) {
            if (! is_string($nama) || preg_match(self::POLA, $nama) !== 1 || ! is_array($p) || ! is_string($p['label'] ?? null)) {
                throw new InvalidArgumentException('Peran organisasi tidak sah: ' . var_export($nama, true));
            }
            $daftar = [];
            foreach ((array) ($p['izin'] ?? []) as $i) {
                if (! is_string($i) || ! isset($izin[$i])) {
                    throw new InvalidArgumentException("Peran {$nama} memakai izin yang tidak terdaftar: " . var_export($i, true));
                }
                $daftar[] = $i;
            }
            $peran[$nama] = [
                'label'      => $p['label'],
                'modul'      => is_string($p['modul'] ?? null) ? $p['modul'] : '',
                'izin'       => array_values(array_unique($daftar)),
                'keterangan' => is_string($p['keterangan'] ?? null) ? $p['keterangan'] : '',
            ];
        }

        $this->izin  = $izin;
        $this->peran = $peran;
    }

    public function adaPeran(string $peran): bool
    {
        return isset($this->peran[$peran]);
    }

    /**
     * Izin dari sekumpulan peran (peran yang tidak lagi didaftarkan modul diabaikan).
     *
     * @param list<string> $peran
     * @return list<string>
     */
    public function izinDari(array $peran): array
    {
        $hasil = [];
        foreach ($peran as $p) {
            foreach ($this->peran[$p]['izin'] ?? [] as $i) {
                $hasil[$i] = true;
            }
        }

        return array_keys($hasil);
    }

    /** @return array<string, array<string, array{label: string, modul: string, izin: list<string>, keterangan: string}>> modul => peran */
    public function peranPerModul(): array
    {
        $hasil = [];
        foreach ($this->peran as $nama => $p) {
            $hasil[$p['modul'] !== '' ? $p['modul'] : 'Lainnya'][$nama] = $p;
        }

        return $hasil;
    }
}
