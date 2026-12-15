<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Database\KonteksSkema;
use AdeMS\Dapur\Database\Pemasang;
use AdeMS\Dapur\Organisasi\DaftarIzin;
use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\NamaTabel;
use AdeMS\Dapur\Organisasi\OrganisasiSkema;
use AdeMS\Dapur\User\BatasanDomain;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\NamaTabel as NamaTabelUser;
use AdeMS\Dapur\User\UserSkema;
use DateTimeImmutable;
use DateTimeZone;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

/**
 * Dasar uji organisasi: database SQLite di memori dengan tabel user dan organisasi, empat akun (a, b, c, d), izin dan
 * peran contoh, serta jam yang bisa dimajukan. Zona waktu website Asia/Jakarta (UTC+7), agar batas hari teruji.
 */
abstract class Basis extends TestCase
{
    protected const LINGKUP = 'kabel.test';

    protected Adapter $db;
    protected K $kelola;
    protected Izin $izin;
    protected DaftarUser $user;
    protected KelolaUndangan $undangan;
    protected DateTimeImmutable $kini;

    protected function setUp(): void
    {
        $this->kini = new DateTimeImmutable('2026-12-14 03:00:00', new DateTimeZone('UTC'));   // 10.00 WIB
        $this->db   = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $this->db->query('PRAGMA foreign_keys = ON', Adapter::QUERY_MODE_EXECUTE);
        $this->pasang();
        foreach (['a', 'b', 'c', 'd'] as $i => $n) {
            $this->db->query(
                'INSERT INTO uji_user (email, nama, kata_sandi, aktif, dibuat_pada, kode) VALUES (?, ?, ?, 1, ?, ?)',
                ["{$n}@contoh.test", 'Nama ' . strtoupper($n), 'x', '2026-01-01 00:00:00', str_repeat((string) ($i + 1), 22)],
            );
        }
        $this->susun();
    }

    /** Memasang semua tabel (bentuk terbaru). */
    protected function pasang(): void
    {
        $p = new Pemasang(new KonteksSkema($this->db, 'uji_'), [new UserSkema(), new OrganisasiSkema()]);
        $p->jalankan($p->rencana());
    }

    /** Membuat ulang layanan (mis. sesudah tabel diperbarui). */
    protected function susun(?BatasanDomain $domain = null): void
    {
        $this->kelola = new K($this->db, new NamaTabel('uji_'), new DaftarIzin([
            'izin'  => [
                'kabel.aset.lihat'   => 'Melihat aset',
                'kabel.aset.ajukan'  => ['label' => 'Ajukan', 'keterangan' => 'Mengajukan perubahan'],
                'kabel.aset.setujui' => 'Menyetujui',
                'uang.buku.lihat'    => 'Melihat buku kas',
            ],
            'peran' => [
                'kabel.teknisi'  => ['label' => 'Teknisi', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat', 'kabel.aset.ajukan']],
                'kabel.pemantau' => ['label' => 'Pemantau', 'modul' => 'Kabel', 'izin' => ['kabel.aset.lihat']],
                'uang.pembaca'   => ['label' => 'Pembaca', 'izin' => ['uang.buku.lihat']],
            ],
        ]), new DateTimeZone('Asia/Jakarta'), fn (): DateTimeImmutable => $this->kini);
        $this->izin     = new Izin($this->kelola);
        $this->user     = new DaftarUser($this->db, new NamaTabelUser('uji_'));
        $this->undangan = new KelolaUndangan($this->db, new NamaTabel('uji_'), $this->kelola, $this->user, null, $domain ?? new BatasanDomain());
    }

    /** Memajukan jam, mis. '+15 days' atau '2026-12-20 17:00:00' (UTC). */
    protected function jam(string $ke): void
    {
        $this->kini = preg_match('/^\d{4}-/', $ke) === 1 ? new DateTimeImmutable($ke, new DateTimeZone('UTC')) : $this->kini->modify($ke);
        // Izin menyimpan hasil per permintaan: jam baru = permintaan baru.
        $this->izin = new Izin($this->kelola);
    }

    /** @return list<string> peristiwa riwayat organisasi, terbaru dulu */
    protected function peristiwa(int $organisasiId): array
    {
        return array_column($this->kelola->riwayat($organisasiId), 'peristiwa');
    }
}
