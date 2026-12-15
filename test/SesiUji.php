<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\User\Sesi;

/** Session di memori untuk uji. */
final class SesiUji implements Sesi
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function ambil(string $kunci): mixed
    {
        return $this->data[$kunci] ?? null;
    }

    public function simpan(string $kunci, mixed $nilai): void
    {
        $this->data[$kunci] = $nilai;
    }

    public function hapus(string $kunci): void
    {
        unset($this->data[$kunci]);
    }

    public function gantiId(): void
    {
    }

    public function hancurkan(): void
    {
        $this->data = [];
    }
}
