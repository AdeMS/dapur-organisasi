<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\Tampil;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Halaman Organisasi: organisasi tempat user menjadi anggota (dan memilih organisasi aktif). Admin website juga melihat
 * semua organisasi di website ini dan bisa membuat organisasi baru dengan admin pertamanya.
 *
 * Undangan yang menunggu jawaban user tampil paling atas, dengan tombol Terima dan Tolak.
 *
 * Aksi (POST):
 * - pilih: menjadikan organisasi (kode) organisasi aktif, lalu kembali ke alamat 'kembali' (jalur di website ini);
 * - buat: membuat organisasi (khusus admin website); admin pertamanya akun dengan email 'email_admin', atau pembuatnya;
 * - undangan_terima, undangan_tolak: menjawab undangan (kode di isian 'undangan'). Dikirim juga oleh tombol di lonceng.
 */
final class OrganisasiHandler extends HandlerOrganisasi
{
    public const TEMPLATE = 'organisasi::daftar';

    protected function tampil(ServerRequestInterface $request, User $user, Sesi $sesi, array $pesan, array $form = [], int $status = 200): ResponseInterface
    {
        $admin  = $this->adminWebsite($request);
        $aktif  = $this->aktif->untuk($sesi, $user->id, $this->lingkup);
        $milik  = $this->kelola->untukUser($user->id, $this->lingkup);

        return $this->penyaji->halaman(self::TEMPLATE, $request, $pesan + $form + [
            'milik'        => $milik,
            'undangan'     => array_map($this->tampilUndangan(...), $this->undangan->untukUser($user->id, $this->lingkup)),
            'tidakBerlaku' => array_map(static fn (array $t): array => $t + [
                'berakhirTampil' => $t['berakhir'] !== null ? Tampil::tanggal($t['berakhir']) : null,
            ], $this->kelola->tidakBerlaku($user->id, $this->lingkup)),
            'kodeAktif'    => $aktif['organisasi']->kode ?? null,
            'semua'        => $admin ? $this->kelola->semua($this->lingkup) : [],
            'adminWebsite' => $admin,
            'alamat'       => $this->alamat,
            'formNama'     => '',
            'formSingkat'  => '',
            'formInisial'  => '',
            'formEmail'    => '',
        ], $status);
    }

    protected function kirim(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface
    {
        return match ($isi['aksi'] ?? null) {
            'pilih' => $this->pilih($sesi, $user, $isi),
            'buat'  => $this->buat($request, $user, $sesi, $isi),
            'undangan_terima', 'undangan_tolak' => $this->jawab($request, $user, $sesi, $isi),
            default => new EmptyResponse(400),
        };
    }

    /**
     * Menerima atau menolak undangan milik user ini.
     *
     * @param array<mixed> $isi
     */
    private function jawab(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface
    {
        $kode = self::teks($isi, 'undangan');
        try {
            if ($isi['aksi'] === 'undangan_tolak') {
                $o = $this->undangan->tolak($kode, $user->id, self::ip($request));

                return $this->alihkan($sesi, $this->alamat, "Undangan bergabung ke {$o->nama} ditolak.");
            }

            $punya = $this->aktif->untuk($sesi, $user->id, $this->lingkup) !== null;
            $o     = $this->undangan->terima($kode, $user->id, self::ip($request));
            if (! $punya) {
                // Organisasi pertamanya: langsung dipakai.
                $sesi->simpan(OrganisasiAktif::SESI, $o->kode);
            }

            return $this->alihkan($sesi, $this->alamat, "Anda sekarang anggota {$o->nama}." . ($punya ? ' Tekan Pakai untuk bekerja di organisasi ini.' : ''));
        } catch (GagalOrganisasi $e) {
            return $this->alihkan($sesi, $this->alamat, null, $e->getMessage());
        }
    }

    /** @param array<mixed> $isi */
    private function pilih(Sesi $sesi, User $user, array $isi): ResponseInterface
    {
        $kode    = self::teks($isi, 'kode');
        $kembali = self::teks($isi, 'kembali');
        // Hanya jalur di website ini (cegah pengalihan ke situs lain).
        if (preg_match('#^/(?![/\\\\])[^\r\n]*$#', $kembali) !== 1) {
            $kembali = $this->alamat;
        }

        if (! $this->aktif->pilih($sesi, $user->id, $this->lingkup, $kode)) {
            return $this->alihkan($sesi, $this->alamat, null, 'Organisasi tidak ditemukan atau Anda bukan anggotanya.');
        }

        return new RedirectResponse($kembali);
    }

    /** @param array<mixed> $isi */
    private function buat(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface
    {
        if (! $this->adminWebsite($request)) {
            return new EmptyResponse(403);
        }

        $nama    = self::teks($isi, 'nama');
        $singkat = self::teks($isi, 'nama_singkat');
        $inisial = self::teks($isi, 'inisial');
        $email   = DaftarUser::normalkanEmail(self::teks($isi, 'email_admin'));
        $form    = ['formNama' => $nama, 'formSingkat' => $singkat, 'formInisial' => $inisial, 'formEmail' => $email];

        $adminId = $user->id;
        if ($email !== '') {
            $calon = $this->daftarUser->cariEmail($email);
            // Admin pertama harus sudah punya akses ke website ini, agar bisa langsung masuk dan mengelola anggota.
            if ($calon === null || $this->daftarUser->peran($calon->id, $this->lingkup) === null) {
                return $this->tampil($request, $user, $sesi, [
                    'pesan' => null,
                    'galat' => "{$email} belum punya akses ke website ini. Tambahkan dulu di halaman User, atau kosongkan email agar Anda menjadi admin pertamanya.",
                ], $form, 422);
            }
            $adminId = $calon->id;
        }

        try {
            $o = $this->kelola->buat($this->lingkup, $nama, $singkat, $inisial, $adminId, $user->id, self::ip($request));
        } catch (GagalOrganisasi $e) {
            return $this->tampil($request, $user, $sesi, ['pesan' => null, 'galat' => $e->getMessage()], $form, 422);
        }

        if ($adminId === $user->id) {
            $sesi->simpan(OrganisasiAktif::SESI, $o->kode);
        }

        return $this->alihkan($sesi, $this->alamatDetail($o), "Organisasi {$o->nama} dibuat.");
    }
}
