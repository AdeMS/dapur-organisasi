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
        /** Kode gambar logo (LogoOrganisasi), atau null bila belum ada. */
        public readonly ?string $logo = null,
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
            isset($b['logo']) && $b['logo'] !== '' ? (string) $b['logo'] : null,
        );
    }

    /** Nama pendek untuk navbar dan daftar: nama singkat bila ada. */
    public function namaPendek(): string
    {
        return $this->namaSingkat ?? $this->nama;
    }

    /** Pengganti logo yang belum ada: inisial, atau huruf pertama tiap kata nama pendek; paling banyak 3 huruf. */
    public function hurufLogo(): string
    {
        if ($this->inisial !== null) {
            return mb_strtoupper(mb_substr((string) preg_replace('/[^\p{L}\p{N}]/u', '', $this->inisial), 0, 3));
        }
        $kata = array_diff(preg_split('/[^\p{L}\p{N}]+/u', $this->namaPendek(), -1, PREG_SPLIT_NO_EMPTY) ?: [], ['PT', 'CV', 'Tbk']);

        return mb_strtoupper(implode('', array_map(static fn (string $k): string => mb_substr($k, 0, 1), array_slice($kata, 0, 3))));
    }

    /** Nama singkat dan inisial yang terisi, mis. "Contoh Jaringan · CJN" (kosong bila keduanya kosong). */
    public function keteranganNama(): string
    {
        return implode(' · ', array_filter([$this->namaSingkat, $this->inisial], static fn (?string $s): bool => $s !== null));
    }
}
