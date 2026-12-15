<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use Laminas\Db\Adapter\Adapter;
use Throwable;

/**
 * Pembantu kecil untuk kelas yang berbicara dengan database: mengutip nama tabel, menjalankan perintah, membaca baris
 * sebagai array, dan transaksi yang ikut transaksi pemanggil bila sudah ada yang berjalan.
 *
 * Kelas pemakai harus punya properti $db (Laminas\Db\Adapter\AdapterInterface).
 */
trait AlatDb
{
    private function q(string $nama): string
    {
        return $this->db->getPlatform()->quoteIdentifier($nama);
    }

    /** @param list<mixed> $nilai */
    private function jalankan(string $sql, array $nilai = []): void
    {
        $this->db->query($sql, $nilai === [] ? Adapter::QUERY_MODE_EXECUTE : $nilai);
    }

    /**
     * @param list<mixed> $nilai
     * @return list<array<string, mixed>>
     */
    private function baris(string $sql, array $nilai = []): array
    {
        $hasil = [];
        foreach ($this->db->query($sql, $nilai === [] ? Adapter::QUERY_MODE_EXECUTE : $nilai) as $r) {
            $hasil[] = is_array($r) ? $r : (array) $r->getArrayCopy();
        }

        return $hasil;
    }

    private function transaksiDb(callable $kerja): mixed
    {
        $koneksi = $this->db->getDriver()->getConnection();
        $pdo     = $koneksi->getResource();
        if (($pdo instanceof \PDO && $pdo->inTransaction()) || $koneksi->inTransaction()) {
            return $kerja();
        }
        $koneksi->beginTransaction();
        try {
            $hasil = $kerja();
            $koneksi->commit();

            return $hasil;
        } catch (Throwable $e) {
            $koneksi->rollback();
            throw $e;
        }
    }

    /** Tanggal dari kolom DATE atau DATETIME sebagai 'Y-m-d' (null bila kosong). */
    private static function tanggal(mixed $nilai): ?string
    {
        return is_string($nilai) && $nilai !== '' ? substr($nilai, 0, 10) : null;
    }
}
