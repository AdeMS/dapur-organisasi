<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\User\FotoUser;
use RuntimeException;

/**
 * Logo organisasi: gambar unggahan diolah ulang menjadi WebP paling besar SISI x SISI piksel (tidak dipotong;
 * transparansi dipertahankan; EXIF dan lokasi GPS terbuang), disimpan di luar folder public dengan nama kode acak, dan
 * dibuka lewat PHP (wajib login). File aslinya tidak disimpan.
 *
 * Folder bawaan <folder inti>/data/upload/organisasi; diganti dengan 'organisasi' => ['folder_logo' => '/path/ke/folder'].
 */
final class LogoOrganisasi
{
    public const SISI      = 512;
    public const POLA_KODE = '[a-f0-9]{32}';

    public function __construct(private readonly string $folder)
    {
    }

    public static function kodeSah(mixed $kode): bool
    {
        return is_string($kode) && preg_match('/^' . self::POLA_KODE . '$/', $kode) === 1;
    }

    /** Server bisa mengolah gambar dan foldernya bisa ditulis (dibuat bila belum ada, izin 2770). */
    public function siap(): bool
    {
        if (! FotoUser::didukung()) {
            return false;
        }
        $baru = [];
        for ($f = $this->folder; ! is_dir($f) && $f !== dirname($f); $f = dirname($f)) {
            $baru[] = $f;
        }
        foreach (array_reverse($baru) as $f) {
            if (@mkdir($f) || is_dir($f)) {
                @chmod($f, 02770);
            }
        }

        return is_dir($this->folder) && is_writable($this->folder);
    }

    public function file(string $kode): ?string
    {
        $file = $this->folder . '/' . $kode . '.webp';

        return self::kodeSah($kode) && is_file($file) ? $file : null;
    }

    /**
     * @return string kode logo baru
     * @throws GagalOrganisasi dengan pesan yang bisa ditampilkan kepada user
     */
    public function simpan(string $fileUnggahan): string
    {
        try {
            $jenis = FotoUser::periksa($fileUnggahan);
        } catch (RuntimeException $e) {
            throw new GagalOrganisasi(str_replace('Foto', 'Logo', $e->getMessage()));
        }
        if (! $this->siap()) {
            throw new GagalOrganisasi('Folder logo belum bisa ditulis oleh web server. Hubungi admin website.');
        }
        $kode = bin2hex(random_bytes(16));
        self::buat($fileUnggahan, $jenis, $this->folder . '/' . $kode . '.webp');

        return $kode;
    }

    public function hapus(?string $kode): void
    {
        $file = $kode === null ? null : $this->file($kode);
        if ($file !== null) {
            @unlink($file);
        }
    }

    private static function buat(string $file, string $jenis, string $tujuan): void
    {
        $asli = @imagecreatefromstring((string) file_get_contents($file));
        if ($asli === false) {
            throw new GagalOrganisasi('File itu bukan gambar yang bisa dibaca.');
        }
        // Foto dari HP menyimpan arahnya di EXIF; diluruskan dulu karena EXIF-nya ikut terbuang.
        $exif  = $jenis === 'image/jpeg' && function_exists('exif_read_data') ? @exif_read_data($file) : false;
        $sudut = match (is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1) {
            3       => 180,
            6       => -90,
            8       => 90,
            default => 0,
        };
        if ($sudut !== 0 && ($putar = imagerotate($asli, $sudut, 0)) !== false) {
            $asli = $putar;
        }

        $l     = imagesx($asli);
        $t     = imagesy($asli);
        $skala = min(1, self::SISI / max($l, $t));
        $lb    = max(1, (int) round($l * $skala));
        $tb    = max(1, (int) round($t * $skala));
        $hasil = imagecreatetruecolor($lb, $tb);
        imagealphablending($hasil, false);
        imagesavealpha($hasil, true);
        imagefill($hasil, 0, 0, (int) imagecolorallocatealpha($hasil, 0, 0, 0, 127));
        imagecopyresampled($hasil, $asli, 0, 0, 0, 0, $lb, $tb, $l, $t);

        $sementara = $tujuan . '.tmp';
        if (! imagewebp($hasil, $sementara, 85) || ! @rename($sementara, $tujuan)) {
            @unlink($sementara);
            throw new GagalOrganisasi('Logo gagal disimpan. Coba lagi.');
        }
        @chmod($tujuan, 0660);
    }
}
