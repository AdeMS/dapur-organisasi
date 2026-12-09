<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

/** Satu perusahaan/organisasi yang terdaftar di satu website (lingkup). */
final class Organisasi
{
    public function __construct(
        public readonly int $id,
        public readonly string $kode,
        public readonly string $lingkup,
        public readonly string $nama,
        public readonly ?string $namaSingkat,
        public readonly bool $aktif,
        public readonly string $dibuatPada,
        public readonly ?string $inisial = null,
    ) {
    }

    /** @param array<string, mixed> $b baris tabel organisasi */
    public static function dariBaris(array $b): self
    {
        return new self(
            (int) $b['id'],
            (string) $b['kode'],
            (string) $b['lingkup'],
            (string) $b['nama'],
            isset($b['nama_singkat']) && $b['nama_singkat'] !== '' ? (string) $b['nama_singkat'] : null,
            (int) $b['aktif'] === 1,
            (string) $b['dibuat_pada'],
            isset($b['inisial']) && $b['inisial'] !== '' ? (string) $b['inisial'] : null,
        );
    }

    /** Nama pendek untuk navbar dan daftar: nama singkat bila ada. */
    public function namaPendek(): string
    {
        return $this->namaSingkat ?? $this->nama;
    }

    /** Nama singkat dan inisial yang terisi, mis. "Asianet · AMT" (kosong bila keduanya kosong). */
    public function keteranganNama(): string
    {
        return implode(' · ', array_filter([$this->namaSingkat, $this->inisial], static fn (?string $s): bool => $s !== null));
    }
}
