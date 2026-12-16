<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use InvalidArgumentException;

/**
 * Jenis hubungan antar organisasi yang didaftarkan modul lewat konfigurasi:
 *
 *     'organisasi' => [
 *         'hubungan' => [
 *             'kabel' => [
 *                 'label'   => 'Kabel',
 *                 'izin'    => 'kabel.aset.lihat',          // harus dimiliki orang di organisasi penerimanya sendiri
 *                 'cakupan' => CakupanKabel::class,          // menerapkan CakupanHubungan
 *                 'tingkat' => [
 *                     'rinci' => ['label' => 'Rinci', 'keterangan' => 'Letak beserta datanya'],
 *                     'umum'  => ['label' => 'Umum', 'keterangan' => 'Hanya letak dan jenisnya'],
 *                 ],
 *                 'jenis'   => [
 *                     'vendor'    => ['label' => 'Vendor', 'ikon' => 'tools', 'keterangan' => '...', 'tingkat' => ['rinci', 'umum']],
 *                     'regulator' => ['label' => 'Regulator', 'ikon' => 'bank', 'keterangan' => '...', 'tingkat' => ['umum']],
 *                 ],
 *             ],
 *         ],
 *     ],
 *
 * 'tingkat' pada jenis menyebut tingkat yang boleh dipakai jenis itu; yang pertama menjadi bawaannya. Hubungan hanya
 * memberi hak MELIHAT; modul tidak boleh memakainya untuk mengizinkan perubahan.
 */
final class DaftarHubungan
{
    private const POLA = '/^[a-z][a-z0-9_]{0,39}$/';

    /**
     * @var array<string, array{label: string, izin: string, cakupan: string, tingkat: array<string, array{label: string, keterangan: string}>, jenis: array<string, array{label: string, ikon: string, keterangan: string, tingkat: list<string>}>}>
     */
    public readonly array $modul;

    /** @param array<mixed> $config isi kunci 'organisasi' => 'hubungan' */
    public function __construct(array $config = [])
    {
        $modul = [];
        foreach ($config as $nama => $m) {
            if (! is_string($nama) || preg_match(self::POLA, $nama) !== 1 || ! is_array($m) || ! is_string($m['label'] ?? null)
                || ! is_string($m['izin'] ?? null) || ! is_string($m['cakupan'] ?? null)) {
                throw new InvalidArgumentException('Hubungan organisasi tidak sah: ' . var_export($nama, true));
            }
            $tingkat = [];
            foreach ((array) ($m['tingkat'] ?? []) as $kunci => $t) {
                $tingkat[self::nama($kunci, $nama)] = ['label' => (string) ($t['label'] ?? $kunci), 'keterangan' => (string) ($t['keterangan'] ?? '')];
            }
            $jenis = [];
            foreach ((array) ($m['jenis'] ?? []) as $kunci => $j) {
                $boleh = array_values(array_filter((array) ($j['tingkat'] ?? []), 'is_string'));
                if ($boleh === [] || array_diff($boleh, array_keys($tingkat)) !== []) {
                    throw new InvalidArgumentException("Jenis hubungan {$nama}.{$kunci} harus menyebut tingkat yang terdaftar.");
                }
                $jenis[self::nama($kunci, $nama)] = [
                    'label'      => (string) ($j['label'] ?? $kunci),
                    'ikon'       => is_string($j['ikon'] ?? null) && preg_match('/^[a-z0-9-]{1,40}$/', $j['ikon']) === 1 ? $j['ikon'] : 'link-45deg',
                    'keterangan' => (string) ($j['keterangan'] ?? ''),
                    'tingkat'    => $boleh,
                ];
            }
            if ($jenis === []) {
                throw new InvalidArgumentException("Hubungan {$nama} tidak punya jenis.");
            }
            $modul[$nama] = ['label' => $m['label'], 'izin' => $m['izin'], 'cakupan' => $m['cakupan'], 'tingkat' => $tingkat, 'jenis' => $jenis];
        }
        $this->modul = $modul;
    }

    public function kosong(): bool
    {
        return $this->modul === [];
    }

    public function labelJenis(string $modul, string $jenis): string
    {
        return $this->modul[$modul]['jenis'][$jenis]['label'] ?? $jenis;
    }

    public function labelTingkat(string $modul, string $tingkat): string
    {
        return $this->modul[$modul]['tingkat'][$tingkat]['label'] ?? $tingkat;
    }

    /** @throws GagalOrganisasi */
    public function periksa(string $modul, string $jenis, string $tingkat): void
    {
        $j = $this->modul[$modul]['jenis'][$jenis] ?? throw new GagalOrganisasi('Pilih jenis hubungannya.');
        if (! in_array($tingkat, $j['tingkat'], true)) {
            throw new GagalOrganisasi("Tingkat itu tidak bisa dipakai untuk {$j['label']}.");
        }
    }

    private static function nama(mixed $kunci, string $modul): string
    {
        if (! is_string($kunci) || preg_match(self::POLA, $kunci) !== 1) {
            throw new InvalidArgumentException("Nama di hubungan {$modul} tidak sah: " . var_export($kunci, true));
        }

        return $kunci;
    }
}
