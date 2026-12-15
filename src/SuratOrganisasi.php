<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Email\GagalKirim;
use AdeMS\Dapur\Email\PengirimEmail;
use AdeMS\Dapur\Email\SuratTemplat;

/**
 * Email dari modul organisasi: undangan bergabung untuk akun yang sudah punya kata sandi. Pengiriman memakai
 * adems/dapur-email, jadi caranya (SMTP, file, atau mati) diatur di sana. Tanpa email pun undangan tetap sampai lewat
 * lonceng dan halaman Organisasi.
 *
 * Akun yang baru dibuat untuk sebuah undangan tidak memakai email ini: ia dikirimi undangan membuat kata sandi dari
 * adems/dapur-user, lalu melihat undangan organisasinya sesudah masuk.
 */
final class SuratOrganisasi
{
    public function __construct(
        private readonly PengirimEmail $pengirim,
        private readonly SuratTemplat $surat,
    ) {
    }

    public function aktif(): bool
    {
        return $this->pengirim->aktif();
    }

    /**
     * @param string      $tautan   alamat lengkap halaman Organisasi (tempat menerima atau menolak)
     * @param string      $sampai   tanggal terakhir undangan bisa dijawab, sudah dalam bentuk tampilan
     * @param string|null $berakhir hari terakhir keanggotaan yang ditawarkan, sudah dalam bentuk tampilan
     * @throws GagalKirim
     */
    public function kirimUndangan(
        string $kepada,
        string $nama,
        string $organisasi,
        string $pengundang,
        string $peran,
        string $namaWebsite,
        string $tautan,
        string $sampai,
        ?string $berakhir = null,
    ): void {
        $this->pengirim->kirim($this->surat->buat('organisasi::email-undangan', [
            'nama'        => $nama,
            'organisasi'  => $organisasi,
            'pengundang'  => $pengundang,
            'peran'       => $peran,
            'namaWebsite' => $namaWebsite,
            'tautan'      => $tautan,
            'sampai'      => $sampai,
            'berakhir'    => $berakhir,
        ], $kepada, "Undangan bergabung ke {$organisasi}", $nama));
    }
}
