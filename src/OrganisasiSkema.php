<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\SkemaModul;

/**
 * Tabel organisasi untuk `php dapur pasang`:
 *
 * - organisasi: perusahaan/organisasi yang terdaftar di satu website (kolom lingkup = domain website, atau 'dashboard'
 *   di inti). Kode acak 22 huruf dipakai di alamat, bukan nomor urut;
 * - organisasi_anggota: user anggota organisasi beserta peran dasarnya ('admin' mengelola anggota, 'anggota');
 * - organisasi_peran: peran modul yang diberikan ke anggota (mis. 'kabel.teknisi'); arti tiap peran (izinnya) ditulis
 *   modul di konfigurasi, bukan di database;
 * - organisasi_riwayat: perubahan organisasi, anggota, dan peran (siapa, kapan, apa).
 *
 * Satu user boleh menjadi anggota beberapa organisasi. Nama organisasi punya dua bentuk pendek yang boleh kosong:
 * nama singkat (mis. Asianet) dan inisial (mis. AMT).
 */
final class OrganisasiSkema implements SkemaModul
{
    public const NAMA = 'organisasi';

    public function nama(): string
    {
        return self::NAMA;
    }

    public function paket(): string
    {
        return 'adems/dapur-organisasi';
    }

    public function butuh(): array
    {
        return ['user'];
    }

    public function tabel(KonteksSkema $k): array
    {
        $t     = new NamaTabel($k->awalan);
        $mysql = $k->platform !== KonteksSkema::SQLITE;
        $id    = $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $ref   = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $akhir = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
        $q     = static fn (string $n): string => $k->kutip($n);

        return array_map($k->tabelSql(...), [
            $t->organisasi => "CREATE TABLE {$q($t->organisasi)} (
                id {$id},
                kode CHAR(22) NOT NULL,
                lingkup VARCHAR(255) NOT NULL,
                nama VARCHAR(150) NOT NULL,
                nama_singkat VARCHAR(30) NULL,
                inisial VARCHAR(10) NULL,
                aktif SMALLINT NOT NULL DEFAULT 1,
                dibuat_oleh {$ref} NULL,
                dibuat_pada DATETIME NOT NULL,
                CONSTRAINT {$q($t->organisasi . '_kode_unik')} UNIQUE (kode),
                CONSTRAINT {$q($t->organisasi . '_oleh_fk')} FOREIGN KEY (dibuat_oleh) REFERENCES {$q($t->user)} (id) ON DELETE SET NULL
            ){$akhir}",
            $t->anggota => "CREATE TABLE {$q($t->anggota)} (
                id {$id},
                organisasi_id {$ref} NOT NULL,
                user_id {$ref} NOT NULL,
                peran VARCHAR(20) NOT NULL DEFAULT 'anggota',
                aktif SMALLINT NOT NULL DEFAULT 1,
                dibuat_pada DATETIME NOT NULL,
                CONSTRAINT {$q($t->anggota . '_unik')} UNIQUE (organisasi_id, user_id),
                CONSTRAINT {$q($t->anggota . '_organisasi_fk')} FOREIGN KEY (organisasi_id) REFERENCES {$q($t->organisasi)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->anggota . '_user_fk')} FOREIGN KEY (user_id) REFERENCES {$q($t->user)} (id) ON DELETE CASCADE
            ){$akhir}",
            $t->peran => "CREATE TABLE {$q($t->peran)} (
                anggota_id {$ref} NOT NULL,
                peran VARCHAR(100) NOT NULL,
                PRIMARY KEY (anggota_id, peran),
                CONSTRAINT {$q($t->peran . '_anggota_fk')} FOREIGN KEY (anggota_id) REFERENCES {$q($t->anggota)} (id) ON DELETE CASCADE
            ){$akhir}",
            $t->riwayat => "CREATE TABLE {$q($t->riwayat)} (
                id {$id},
                organisasi_id {$ref} NOT NULL,
                pelaku_id {$ref} NULL,
                sasaran_id {$ref} NULL,
                peristiwa VARCHAR(30) NOT NULL,
                keterangan VARCHAR(255) NULL,
                ip VARCHAR(45) NULL,
                waktu DATETIME NOT NULL,
                CONSTRAINT {$q($t->riwayat . '_organisasi_fk')} FOREIGN KEY (organisasi_id) REFERENCES {$q($t->organisasi)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->riwayat . '_pelaku_fk')} FOREIGN KEY (pelaku_id) REFERENCES {$q($t->user)} (id) ON DELETE SET NULL,
                CONSTRAINT {$q($t->riwayat . '_sasaran_fk')} FOREIGN KEY (sasaran_id) REFERENCES {$q($t->user)} (id) ON DELETE SET NULL
            ){$akhir}",
        ]);
    }

    public function kolom(KonteksSkema $k): array
    {
        $t = new NamaTabel($k->awalan);

        // Inisial organisasi (mis. AMT), boleh kosong; datang sesudah tabel organisasi pertama kali dibuat di tes.
        return [$t->organisasi => ['inisial' => $k->kolomSql('VARCHAR(10) NULL')]];
    }

    public function indeks(KonteksSkema $k): array
    {
        $t = new NamaTabel($k->awalan);
        $i = static fn (string $nama, string $tabel, string $kolom): string => sprintf('CREATE INDEX %s ON %s (%s)', $k->kutip($nama), $k->kutip($tabel), $kolom);

        return [
            $t->organisasi . '_lingkup_idx' => $i($t->organisasi . '_lingkup_idx', $t->organisasi, 'lingkup'),
            $t->anggota . '_user_idx'       => $i($t->anggota . '_user_idx', $t->anggota, 'user_id'),
            $t->riwayat . '_waktu_idx'      => $i($t->riwayat . '_waktu_idx', $t->riwayat, 'organisasi_id, waktu'),
        ];
    }

    public function langkah(KonteksSkema $k): array
    {
        return [];
    }
}
