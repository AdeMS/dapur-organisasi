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
 * - organisasi_riwayat: perubahan organisasi, anggota, dan peran (siapa, kapan, apa);
 * - organisasi_undangan: undangan menjadi anggota yang menunggu jawaban orang yang diundang (terima atau tolak),
 *   beserta peran dan masa berlaku yang akan diberikan;
 * - organisasi_hubungan: akses melihat data yang diberikan satu organisasi (pemberi) ke organisasi lain (penerima) di
 *   website yang sama. Bagian mana yang dibuka dicatat modulnya (CakupanHubungan), bukan di sini;
 * - organisasi_hubungan_anggota: orang di pihak penerima yang boleh memakainya, selain Admin Organisasinya.
 *
 * Satu user boleh menjadi anggota beberapa organisasi. Nama organisasi punya dua bentuk pendek yang boleh kosong:
 * nama singkat (mis. Contoh) dan inisial (mis. CJN). Kolom logo berisi kode gambarnya (lihat LogoOrganisasi).
 *
 * Keanggotaan dan tiap peran modul boleh punya tanggal berakhir (kolom berakhir, hari terakhir berlaku), dan anggota
 * bisa ditangguhkan (kolom ditangguhkan_pada) tanpa kehilangan perannya.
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
                logo VARCHAR(32) NULL,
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
                berakhir DATE NULL,
                ditangguhkan_pada DATETIME NULL,
                CONSTRAINT {$q($t->anggota . '_unik')} UNIQUE (organisasi_id, user_id),
                CONSTRAINT {$q($t->anggota . '_organisasi_fk')} FOREIGN KEY (organisasi_id) REFERENCES {$q($t->organisasi)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->anggota . '_user_fk')} FOREIGN KEY (user_id) REFERENCES {$q($t->user)} (id) ON DELETE CASCADE
            ){$akhir}",
            $t->peran => "CREATE TABLE {$q($t->peran)} (
                anggota_id {$ref} NOT NULL,
                peran VARCHAR(100) NOT NULL,
                berakhir DATE NULL,
                PRIMARY KEY (anggota_id, peran),
                CONSTRAINT {$q($t->peran . '_anggota_fk')} FOREIGN KEY (anggota_id) REFERENCES {$q($t->anggota)} (id) ON DELETE CASCADE
            ){$akhir}",
            // Peran buatan organisasi. Pada anggota dan undangan dicatat sebagai 'buatan:<kode>'.
            $t->peranBuatan => "CREATE TABLE {$q($t->peranBuatan)} (
                id {$id},
                organisasi_id {$ref} NOT NULL,
                kode CHAR(22) NOT NULL,
                nama VARCHAR(60) NOT NULL,
                keterangan VARCHAR(200) NULL,
                izin_dikenal TEXT NULL,
                dibuat_oleh {$ref} NULL,
                dibuat_pada DATETIME NOT NULL,
                diubah_pada DATETIME NULL,
                CONSTRAINT {$q($t->peranBuatan . '_kode_unik')} UNIQUE (kode),
                CONSTRAINT {$q($t->peranBuatan . '_organisasi_fk')} FOREIGN KEY (organisasi_id) REFERENCES {$q($t->organisasi)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->peranBuatan . '_oleh_fk')} FOREIGN KEY (dibuat_oleh) REFERENCES {$q($t->user)} (id) ON DELETE SET NULL
            ){$akhir}",
            $t->peranIzin => "CREATE TABLE {$q($t->peranIzin)} (
                peran_id {$ref} NOT NULL,
                izin VARCHAR(100) NOT NULL,
                PRIMARY KEY (peran_id, izin),
                CONSTRAINT {$q($t->peranIzin . '_peran_fk')} FOREIGN KEY (peran_id) REFERENCES {$q($t->peranBuatan)} (id) ON DELETE CASCADE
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
            $t->undangan => "CREATE TABLE {$q($t->undangan)} (
                id {$id},
                kode CHAR(22) NOT NULL,
                organisasi_id {$ref} NOT NULL,
                user_id {$ref} NOT NULL,
                email VARCHAR(254) NOT NULL,
                peran VARCHAR(20) NOT NULL DEFAULT 'anggota',
                peran_modul VARCHAR(2000) NULL,
                berakhir DATE NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'menunggu',
                akun_baru SMALLINT NOT NULL DEFAULT 0,
                pengundang_id {$ref} NULL,
                dibuat_pada DATETIME NOT NULL,
                kedaluwarsa_pada DATETIME NOT NULL,
                diputuskan_pada DATETIME NULL,
                CONSTRAINT {$q($t->undangan . '_kode_unik')} UNIQUE (kode),
                CONSTRAINT {$q($t->undangan . '_organisasi_fk')} FOREIGN KEY (organisasi_id) REFERENCES {$q($t->organisasi)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->undangan . '_user_fk')} FOREIGN KEY (user_id) REFERENCES {$q($t->user)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->undangan . '_pengundang_fk')} FOREIGN KEY (pengundang_id) REFERENCES {$q($t->user)} (id) ON DELETE SET NULL
            ){$akhir}",
            $t->hubungan => "CREATE TABLE {$q($t->hubungan)} (
                id {$id},
                kode CHAR(22) NOT NULL,
                pemberi_id {$ref} NOT NULL,
                penerima_id {$ref} NOT NULL,
                modul VARCHAR(40) NOT NULL,
                jenis VARCHAR(40) NOT NULL,
                tingkat VARCHAR(40) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'menunggu',
                berakhir DATE NULL,
                catatan VARCHAR(255) NULL,
                dibuat_oleh {$ref} NULL,
                dibuat_pada DATETIME NOT NULL,
                kedaluwarsa_pada DATETIME NOT NULL,
                diputuskan_oleh {$ref} NULL,
                diputuskan_pada DATETIME NULL,
                diubah_pada DATETIME NULL,
                terakhir_dipakai DATETIME NULL,
                CONSTRAINT {$q($t->hubungan . '_kode_unik')} UNIQUE (kode),
                CONSTRAINT {$q($t->hubungan . '_pemberi_fk')} FOREIGN KEY (pemberi_id) REFERENCES {$q($t->organisasi)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->hubungan . '_penerima_fk')} FOREIGN KEY (penerima_id) REFERENCES {$q($t->organisasi)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->hubungan . '_oleh_fk')} FOREIGN KEY (dibuat_oleh) REFERENCES {$q($t->user)} (id) ON DELETE SET NULL,
                CONSTRAINT {$q($t->hubungan . '_putus_fk')} FOREIGN KEY (diputuskan_oleh) REFERENCES {$q($t->user)} (id) ON DELETE SET NULL
            ){$akhir}",
            $t->hubunganAnggota => "CREATE TABLE {$q($t->hubunganAnggota)} (
                hubungan_id {$ref} NOT NULL,
                user_id {$ref} NOT NULL,
                dibuat_pada DATETIME NOT NULL,
                PRIMARY KEY (hubungan_id, user_id),
                CONSTRAINT {$q($t->hubunganAnggota . '_hubungan_fk')} FOREIGN KEY (hubungan_id) REFERENCES {$q($t->hubungan)} (id) ON DELETE CASCADE,
                CONSTRAINT {$q($t->hubunganAnggota . '_user_fk')} FOREIGN KEY (user_id) REFERENCES {$q($t->user)} (id) ON DELETE CASCADE
            ){$akhir}",
        ]);
    }

    public function kolom(KonteksSkema $k): array
    {
        $t = new NamaTabel($k->awalan);

        return [
            // Inisial organisasi (mis. CJN), boleh kosong; datang sesudah tabel organisasi pertama kali dibuat di tes.
            $t->organisasi => ['inisial' => $k->kolomSql('VARCHAR(10) NULL'), 'logo' => $k->kolomSql('VARCHAR(32) NULL')],
            // 1.1: masa berlaku keanggotaan dan peran modul (hari terakhir berlaku), dan penangguhan anggota.
            $t->anggota    => ['berakhir' => $k->kolomSql('DATE NULL'), 'ditangguhkan_pada' => $k->kolomSql('DATETIME NULL')],
            $t->peran      => ['berakhir' => $k->kolomSql('DATE NULL')],
        ];
    }

    public function indeks(KonteksSkema $k): array
    {
        $t = new NamaTabel($k->awalan);
        $i = static fn (string $nama, string $tabel, string $kolom): string => sprintf('CREATE INDEX %s ON %s (%s)', $k->kutip($nama), $k->kutip($tabel), $kolom);

        return [
            $t->organisasi . '_lingkup_idx' => $i($t->organisasi . '_lingkup_idx', $t->organisasi, 'lingkup'),
            $t->anggota . '_user_idx'       => $i($t->anggota . '_user_idx', $t->anggota, 'user_id'),
            $t->peranBuatan . '_organisasi_idx' => $i($t->peranBuatan . '_organisasi_idx', $t->peranBuatan, 'organisasi_id'),
            $t->riwayat . '_waktu_idx'      => $i($t->riwayat . '_waktu_idx', $t->riwayat, 'organisasi_id, waktu'),
            $t->undangan . '_user_idx'      => $i($t->undangan . '_user_idx', $t->undangan, 'user_id, status'),
            $t->undangan . '_organisasi_idx' => $i($t->undangan . '_organisasi_idx', $t->undangan, 'organisasi_id, status'),
            $t->hubungan . '_pemberi_idx'   => $i($t->hubungan . '_pemberi_idx', $t->hubungan, 'pemberi_id, status'),
            $t->hubungan . '_penerima_idx'  => $i($t->hubungan . '_penerima_idx', $t->hubungan, 'penerima_id, status'),
            $t->hubunganAnggota . '_user_idx' => $i($t->hubunganAnggota . '_user_idx', $t->hubunganAnggota, 'user_id'),
        ];
    }

    public function langkah(KonteksSkema $k): array
    {
        return [];
    }
}
