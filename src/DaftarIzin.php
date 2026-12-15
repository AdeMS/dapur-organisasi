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
 *
 * Izin boleh juga ditulis dengan label pendek untuk judul kolom di halaman "Siapa boleh apa":
 *
 *     'kabel.aset.lihat' => ['label' => 'Lihat aset', 'keterangan' => 'Melihat aset dan peta'],
 *
 * Kunci 'butuh' menyebut izin yang harus ikut dimiliki; saat admin organisasi menyusun peran buatan, izin itu ikut
 * tercentang:
 *
 *     'kabel.aset.ubah' => ['label' => 'Ubah aset', 'keterangan' => '...', 'butuh' => ['kabel.aset.lihat']],
 *
 * Peran buatan organisasi (KelolaPeran) ditambahkan lewat denganBuatan(), sehingga dibaca sama seperti peran bawaan.
 */
final class DaftarIzin
{
    /** Awalan nama peran buatan organisasi: 'buatan:<kode>'. POLA melarang titik dua, jadi tidak bisa bentrok. */
    public const BUATAN = 'buatan:';

    /** Judul kelompok peran buatan di daftar pilihan peran. */
    public const MODUL_BUATAN = 'Peran buatan';

    private const POLA = '/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/';

    /** @var array<string, string> izin => keterangan */
    public readonly array $izin;

    /** @var array<string, string> izin => label pendek (bawaan: keterangannya) */
    public readonly array $labelIzin;

    /** @var array<string, list<string>> izin => izin lain yang dibutuhkannya (langsung) */
    public readonly array $butuh;

    /** @var array<string, array{label: string, modul: string, izin: list<string>, keterangan: string}> */
    public readonly array $peran;

    /** @var array<mixed> */
    private readonly array $config;

    /**
     * @param array<mixed> $config isi kunci 'organisasi'
     * @param array<string, array{label: string, modul: string, izin: list<string>, keterangan: string}> $buatan hanya dari denganBuatan()
     */
    public function __construct(array $config = [], array $buatan = [])
    {
        $izin  = [];
        $label = [];
        $butuh = [];
        foreach ((array) ($config['izin'] ?? []) as $nama => $isi) {
            // Bentuk singkat: 'nama' => 'keterangan'. Bentuk lengkap: 'nama' => ['label' => ..., 'keterangan' => ...].
            $keterangan = is_array($isi) ? ($isi['keterangan'] ?? $isi['label'] ?? null) : $isi;
            if (! is_string($nama) || preg_match(self::POLA, $nama) !== 1 || ! is_string($keterangan)) {
                throw new InvalidArgumentException('Izin organisasi tidak sah: ' . var_export($nama, true));
            }
            $izin[$nama]  = $keterangan;
            $butuh[$nama] = is_array($isi) ? array_values(array_filter((array) ($isi['butuh'] ?? []), 'is_string')) : [];
            $label[$nama] = is_array($isi) && is_string($isi['label'] ?? null) && $isi['label'] !== '' ? $isi['label'] : $keterangan;
        }

        foreach ($butuh as $nama => $daftar) {
            if (($asing = array_diff($daftar, array_keys($izin))) !== []) {
                throw new InvalidArgumentException("Izin {$nama} membutuhkan izin yang tidak terdaftar: " . implode(', ', $asing));
            }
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

        $this->izin      = $izin;
        $this->labelIzin = $label;
        $this->butuh     = $butuh;
        // Peran buatan dari denganBuatan(): namanya berbentuk 'buatan:<kode>' dan izinnya sudah disaring.
        $this->peran     = $peran + $buatan;
        $this->config    = $config;
    }

    /**
     * Daftar yang sama ditambah peran buatan satu organisasi. Izin yang tidak lagi didaftarkan modul dilewati.
     *
     * @param array<string, array{nama: string, keterangan: string, izin: list<string>}> $buatan kode => peran
     */
    public function denganBuatan(array $buatan): self
    {
        $peran = [];
        foreach ($buatan as $kode => $p) {
            $peran[self::BUATAN . $kode] = [
                'label'      => $p['nama'],
                'modul'      => '',
                'izin'       => array_values(array_filter($p['izin'], fn (string $i): bool => isset($this->izin[$i]))),
                'keterangan' => $p['keterangan'],
            ];
        }

        return new self($this->config, $peran);
    }

    /**
     * Izin yang dipilih beserta semua izin yang dibutuhkannya, menurut urutan pendaftaran.
     *
     * @param list<string> $izin
     * @return list<string>
     */
    public function denganKebutuhan(array $izin): array
    {
        $hasil = [];
        while ($izin !== []) {
            $i = array_pop($izin);
            if (! isset($hasil[$i])) {
                $hasil[$i] = true;
                array_push($izin, ...($this->butuh[$i] ?? []));
            }
        }

        return array_values(array_filter(array_keys($this->izin), static fn (string $i): bool => isset($hasil[$i])));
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

    /**
     * Izin per modul. Modul sebuah izin adalah awalan namanya (sebelum titik pertama); labelnya diambil dari peran
     * berawalan sama yang menyebut 'modul', atau awalan itu sendiri.
     *
     * @return array<string, array{label: string, izin: array<string, string>}> awalan => [label modul, izin => keterangan]
     */
    public function izinPerModul(): array
    {
        $label = [];
        foreach ($this->peran as $nama => $p) {
            $awalan = strstr($nama, '.', true);
            if ($p['modul'] !== '' && ! isset($label[$awalan])) {
                $label[$awalan] = $p['modul'];
            }
        }

        $hasil = [];
        foreach ($this->izin as $nama => $keterangan) {
            $awalan = (string) strstr($nama, '.', true);
            $hasil[$awalan] ??= ['label' => $label[$awalan] ?? ucfirst($awalan), 'izin' => []];
            $hasil[$awalan]['izin'][$nama] = $keterangan;
        }

        return $hasil;
    }

    /** Label peran untuk tampilan, mis. "Kabel: Pengelola aset" (nama peran itu sendiri bila tidak terdaftar lagi). */
    public function labelPeran(string $peran): string
    {
        $p = $this->peran[$peran] ?? null;

        return $p === null ? $peran : ($p['modul'] !== '' ? $p['modul'] . ': ' : '') . $p['label'];
    }

    /** @return array<string, array<string, array{label: string, modul: string, izin: list<string>, keterangan: string}>> modul => peran */
    public function peranPerModul(): array
    {
        $hasil = [];
        foreach ($this->peran as $nama => $p) {
            $modul = str_starts_with($nama, self::BUATAN) ? self::MODUL_BUATAN : ($p['modul'] !== '' ? $p['modul'] : 'Lainnya');
            $hasil[$modul][$nama] = $p;
        }

        return $hasil;
    }
}
