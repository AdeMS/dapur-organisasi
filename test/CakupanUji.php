<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Organisasi\CakupanHubungan;
use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\Organisasi;

/** Cakupan tiruan untuk uji: satu daftar kata, disimpan di memori. */
final class CakupanUji implements CakupanHubungan
{
    /** @var array<int, list<string>> */
    public array $isi = [];

    public function isian(Organisasi $pemberi, ?int $hubunganId, ?array $isi): array
    {
        return ['templat' => 'uji::cakupan', 'data' => ['kata' => $isi['kata'] ?? $this->isi[$hubunganId] ?? []]];
    }

    public function periksa(Organisasi $pemberi, array $isi): array
    {
        $kata = array_values(array_filter((array) ($isi['kata'] ?? []), 'is_string'));

        return $kata === [] ? throw new GagalOrganisasi('Pilih paling sedikit satu.') : ['kata' => $kata];
    }

    public function tinjau(Organisasi $pemberi, array $cakupan): array
    {
        return ['ringkas' => implode(', ', $cakupan['kata']), 'satuan' => 'kata', 'jumlah' => array_map(static fn (string $k): array => ['label' => $k, 'n' => 1], $cakupan['kata'])];
    }

    public function simpan(int $hubunganId, array $cakupan): void
    {
        $this->isi[$hubunganId] = $cakupan['kata'];
    }

    public function ringkasan(Organisasi $pemberi, int $hubunganId): string
    {
        return implode(', ', $this->isi[$hubunganId] ?? ['Belum membuka apa pun']);
    }
}
