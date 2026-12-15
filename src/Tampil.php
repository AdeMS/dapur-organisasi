<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use DateTimeImmutable;
use DateTimeZone;

/** Tanggal dalam bentuk yang dibaca orang, untuk notifikasi dan email (di halaman dipakai juga agar seragam). */
final class Tampil
{
    private const BULAN = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    /** '2026-12-31' menjadi '31 Des 2026' (teks lain dikembalikan apa adanya). */
    public static function tanggal(?string $ymd): string
    {
        if ($ymd === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m) !== 1 || ! isset(self::BULAN[(int) $m[2]])) {
            return (string) $ymd;
        }

        return (int) $m[3] . ' ' . self::BULAN[(int) $m[2]] . ' ' . $m[1];
    }

    /** Jarak sebuah tanggal dari hari ini: 'hari ini', 'besok', '3 hari lagi', 'kemarin', '5 hari lalu'. */
    public static function jarak(string $ymd, string $hariIni): string
    {
        $a = DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10));
        $b = DateTimeImmutable::createFromFormat('!Y-m-d', substr($hariIni, 0, 10));
        if ($a === false || $b === false) {
            return '';
        }
        $hari = (int) $b->diff($a)->format('%r%a');

        return match (true) {
            $hari === 0  => 'hari ini',
            $hari === 1  => 'besok',
            $hari === -1 => 'kemarin',
            $hari > 0    => "{$hari} hari lagi",
            default      => abs($hari) . ' hari lalu',
        };
    }

    /** Waktu UTC dari database ('Y-m-d H:i:s') dalam zona tampilan, 'Y-m-d H:i'. */
    public static function waktu(string $utc, DateTimeZone $zona): string
    {
        try {
            return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($zona)->format('Y-m-d H:i');
        } catch (\Exception) {
            return $utc;
        }
    }

    /** Tanggal (zona tampilan) dari waktu UTC database, 'Y-m-d'. */
    public static function hari(string $utc, DateTimeZone $zona): string
    {
        return substr(self::waktu($utc, $zona), 0, 10);
    }
}
