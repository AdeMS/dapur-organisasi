<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Email\GagalKirim;
use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\SuratOrganisasi;
use AdeMS\Dapur\Organisasi\Tampil;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\KataSandiSementara;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\RiwayatAkun;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\SuratUser;
use AdeMS\Dapur\User\TokenUser;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Detail satu organisasi (/organisasi/<kode>): data organisasi, anggota beserta peran dasar, peran modul, masa berlaku,
 * dan statusnya, undangan yang menunggu, dan riwayat. Bisa dibuka anggota yang keanggotaannya berlaku dan admin website;
 * diubah oleh admin organisasi dan admin website.
 *
 * Anggota baru masuk lewat UNDANGAN (email): orang yang diundang menjadi anggota setelah menerimanya.
 * - Akun yang sudah ada dikabari lewat lonceng dan halaman Organisasi, serta email bila pengiriman email aktif. Bila
 *   akun itu belum punya akses ke website ini, akses sebagai anggota website diberikan sekalian agar ia bisa masuk dan
 *   menjawab (tercatat di riwayat akun).
 * - Email yang belum terdaftar dibuatkan akun lalu dikirimi undangan membuat kata sandi (48 jam); sesudah masuk ia
 *   menjawab undangan organisasinya. Ini butuh pengiriman email aktif; tanpa itu admin website membuat akunnya dulu di
 *   halaman User.
 * - Mengundang akun sendiri (admin website yang belum menjadi anggota) langsung menjadikannya anggota.
 * Batasan domain email website ('user' => ['domain_email']) tetap berlaku untuk akses baru.
 */
final class OrganisasiDetailHandler extends HandlerOrganisasi
{
    public const TEMPLATE = 'organisasi::detail';

    public const PANJANG_EMAIL_MAKS = 254;
    public const PANJANG_NAMA_MAKS  = 100;

    public function __construct(
        KelolaOrganisasi $kelola,
        Izin $izin,
        OrganisasiAktif $aktif,
        PenyajiHalaman $penyaji,
        string $lingkup,
        string $alamat,
        DateTimeZone $zona,
        DaftarUser $daftarUser,
        KelolaUndangan $undangan,
        private readonly ?RiwayatAkun $riwayatAkun = null,
        private readonly ?TokenUser $token = null,
        private readonly ?SuratUser $surat = null,
        private readonly string $namaWebsite = '',
        /** Alamat halaman membuat kata sandi dari tautan undangan (Pintu::alamatAturSandi()). */
        private readonly string $alamatAturSandi = '',
        private readonly ?SuratOrganisasi $suratOrganisasi = null,
    ) {
        parent::__construct($kelola, $izin, $aktif, $penyaji, $lingkup, $alamat, $zona, $daftarUser, $undangan);
    }

    protected function tampil(ServerRequestInterface $request, User $user, Sesi $sesi, array $pesan, array $form = [], int $status = 200): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o)) {
            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamat], 404);
        }

        $kelola  = $this->bolehKelola($request, $user, $o);
        $daftar  = $this->kelola->daftarIzin($o->id);
        $kini    = $this->kelola->hariIni();
        $anggota = array_map(fn (array $a): array => $a + [
            'diriSendiri'    => $a['user_id'] === $user->id,
            'sejakTampil'    => $this->waktu($a['sejak']),
            'berakhirTampil' => $a['berakhir'] !== null ? Tampil::tanggal($a['berakhir']) : null,
            'berakhirJarak'  => $a['berakhir'] !== null ? Tampil::jarak($a['berakhir'], $kini) : null,
            'labelModul'     => array_map(static fn (string $p, array $r): array => [
                'peran'    => $p,
                'label'    => $daftar->labelPeran($p),
                'berakhir' => $r['berakhir'] !== null ? Tampil::tanggal($r['berakhir']) : null,
                'berlaku'  => $r['berlaku'],
            ], array_keys($a['peran_rinci']), $a['peran_rinci']),
        ], $this->kelola->anggota($o->id));
        if (! $kelola) {
            // Anggota biasa hanya melihat rekan yang keanggotaannya berlaku (tanpa status penangguhan orang lain).
            $anggota = array_values(array_filter($anggota, static fn (array $a): bool => $a['berlaku']));
        }

        return $this->penyaji->halaman(self::TEMPLATE, $request, $pesan + $form + [
            'organisasi'    => $o,
            'anggota'       => $anggota,
            'undangan'      => $kelola ? array_map($this->tampilUndangan(...), $this->undangan->untukOrganisasi($o->id)) : [],
            'riwayat'       => $kelola ? array_map(fn (array $r): array => ['waktuTampil' => $this->waktu($r['waktu'])] + $r, $this->kelola->riwayat($o->id)) : [],
            'bolehKelola'   => $kelola,
            'adminWebsite'  => $this->adminWebsite($request),
            'peranModul'    => $daftar->peranPerModul(),
            'labelPeran'    => KelolaOrganisasi::LABEL_PERAN,
            'izinSaya'      => $this->izin->izinUser($user->id, $o),
            'bisaUndang'    => $this->bisaUndang(),
            'emailAktif'    => $this->suratOrganisasi !== null && $this->surat !== null && $this->suratOrganisasi->aktif(),
            'lengkap'       => $this->kelola->lengkap(),
            'pesanPasang'   => KelolaOrganisasi::PESAN_PERLU_PASANG,
            'hariIni'       => $kini,
            'hariUndangan'  => KelolaUndangan::HARI_BERLAKU,
            'alamat'        => $this->alamat,
            'alamatDetail'  => $this->alamatDetail($o),
            'alamatPeran'   => $this->alamatPeran($o),
            'alamatAkses'   => $this->alamatAkses($o),
            'kodeAktif'     => $this->aktif->untuk($sesi, $user->id, $this->lingkup)['organisasi']->kode ?? null,
            'formEmail'     => '',
            'formNama'      => '',
            'formPeran'     => KelolaOrganisasi::PERAN_ANGGOTA,
            'formModul'     => [],
            'formBerakhir'  => '',
        ], $status);
    }

    protected function kirim(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o)) {
            return new EmptyResponse(404);
        }
        if (! $this->bolehKelola($request, $user, $o)) {
            return new EmptyResponse(403);
        }

        $ip     = self::ip($request);
        $alamat = $this->alamatDetail($o);
        try {
            switch ($isi['aksi'] ?? null) {
                case 'ubah':
                    $this->kelola->ubah($o, self::teks($isi, 'nama'), self::teks($isi, 'nama_singkat'), self::teks($isi, 'inisial'), $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, 'Data organisasi disimpan.');

                case 'aktif':
                    if (! $this->adminWebsite($request)) {
                        return new EmptyResponse(403);
                    }
                    $aktif = ($isi['aktif'] ?? '') === '1';
                    $this->kelola->aturAktif($o, $aktif, $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, $aktif ? 'Organisasi diaktifkan.' : 'Organisasi dinonaktifkan. Anggotanya tidak bisa memakainya sampai diaktifkan lagi.');

                case 'undang':
                    return $this->undang($request, $user, $sesi, $o, $isi);

                case 'undangan_batal':
                    $this->undangan->batalkan($o, self::teks($isi, 'undangan'), $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, 'Undangan dibatalkan.');

                case 'undangan_ulang':
                    $u = $this->undangan->kirimUlang($o, self::teks($isi, 'undangan'), $user->id, $ip);

                    return $this->kabarUndangan($request, $user, $sesi, $o, $u, true);

                case 'peran':
                    $sasaran = $this->sasaran($isi);
                    $this->kelola->ubahPeran($o, $sasaran->id, self::teks($isi, 'peran'), $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, "Peran {$sasaran->nama} diubah.");

                case 'peran_modul':
                    $sasaran = $this->sasaran($isi);
                    $this->kelola->aturPeranModul($o, $sasaran->id, self::daftarTeks($isi, 'peran_modul'), $user->id, $ip, self::petaTeks($isi, 'peran_berakhir'));

                    return $this->alihkan($sesi, $alamat, "Peran modul {$sasaran->nama} disimpan.");

                case 'masa':
                    $sasaran  = $this->sasaran($isi);
                    $berakhir = self::teks($isi, 'berakhir');
                    $this->kelola->aturMasaBerlaku($o, $sasaran->id, $berakhir === '' ? null : $berakhir, $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, $berakhir === ''
                        ? "Keanggotaan {$sasaran->nama} kini tanpa batas waktu."
                        : "Keanggotaan {$sasaran->nama} berlaku sampai " . Tampil::tanggal($berakhir) . '.');

                case 'tangguhkan':
                    $sasaran = $this->sasaran($isi);
                    $this->kelola->tangguhkan($o, $sasaran->id, self::teks($isi, 'alasan'), $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, "{$sasaran->nama} ditangguhkan. Haknya berhenti sampai diaktifkan lagi; perannya tetap tersimpan.");

                case 'lanjutkan':
                    $sasaran = $this->sasaran($isi);
                    $this->kelola->lanjutkan($o, $sasaran->id, $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, "{$sasaran->nama} diaktifkan lagi.");

                case 'keluarkan':
                    $sasaran = $this->sasaran($isi);
                    $this->kelola->keluarkan($o, $sasaran->id, $user->id, $ip);

                    return $this->alihkan($sesi, $alamat, "{$sasaran->nama} dikeluarkan dari organisasi.");

                default:
                    return new EmptyResponse(400);
            }
        } catch (GagalOrganisasi $e) {
            return $this->alihkan($sesi, $alamat, null, $e->getMessage());
        }
    }

    /** @param array<mixed> $isi */
    private function undang(ServerRequestInterface $request, User $admin, Sesi $sesi, Organisasi $o, array $isi): ResponseInterface
    {
        $email    = DaftarUser::normalkanEmail(self::teks($isi, 'email'));
        $nama     = self::teks($isi, 'nama');
        $peran    = self::teks($isi, 'peran');
        $modul    = $peran === KelolaOrganisasi::PERAN_ADMIN ? [] : self::daftarTeks($isi, 'peran_modul');
        $berakhir = self::teks($isi, 'berakhir');
        $form     = ['formEmail' => $email, 'formNama' => $nama, 'formPeran' => $peran, 'formModul' => $modul, 'formBerakhir' => $berakhir];
        $galat    = fn (string $pesan, int $status = 422): ResponseInterface => $this->tampil($request, $admin, $sesi, ['pesan' => null, 'galat' => $pesan], $form, $status);

        if (! $this->undangan->tersedia()) {
            return $galat(KelolaOrganisasi::PESAN_PERLU_PASANG, 503);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > self::PANJANG_EMAIL_MAKS) {
            return $galat('Email tidak sah.');
        }
        if (! in_array($peran, KelolaOrganisasi::PERAN, true)) {
            return $galat('Peran tidak dikenal.');
        }

        $ip      = self::ip($request);
        $sampai  = $berakhir === '' ? null : $berakhir;
        $sasaran = $this->daftarUser->cariEmail($email);

        try {
            if ($sasaran !== null && $sasaran->id === $admin->id) {
                // Admin website yang belum menjadi anggota: bergabung langsung, tidak perlu menjawab undangannya sendiri.
                $this->kelola->tambahAnggota($o, $admin->id, $peran, $admin->id, $ip, $sampai, $modul);

                return $this->alihkan($sesi, $this->alamatDetail($o), "Anda sekarang anggota {$o->nama}.");
            }

            if ($sasaran === null) {
                if (! $this->bisaUndang()) {
                    return $galat("Belum ada akun dengan email {$email}, dan undangan membuat kata sandi tidak bisa dikirim karena pengiriman email belum diaktifkan. Minta admin website membuat akunnya di halaman User, lalu undang lagi.");
                }
                if ($nama === '' || mb_strlen($nama, 'UTF-8') > self::PANJANG_NAMA_MAKS || preg_match('/[\x00-\x1f\x7f]/u', $nama) !== 0) {
                    return $galat(sprintf('Belum ada akun dengan email %s. Isi namanya (paling panjang %d karakter) agar akun dibuat dan undangan dikirim.', $email, self::PANJANG_NAMA_MAKS));
                }
                $u = $this->undangan->undangAkunBaru($o, $email, $nama, KataSandiSementara::buat(), $peran, $modul, $sampai, $admin->id, $ip)['undangan'];
            } else {
                $u = $this->undangan->undang($o, $sasaran, $email, $peran, $modul, $sampai, $admin->id, $ip);
            }
        } catch (GagalOrganisasi $e) {
            return $galat($e->getMessage());
        }

        return $this->kabarUndangan($request, $admin, $sesi, $o, $u, false);
    }

    /**
     * Mengirim email undangan lalu kembali ke halaman organisasi dengan kabar hasilnya. Undangannya sendiri sudah
     * tersimpan: email yang gagal tidak membatalkannya.
     *
     * @param array<string, mixed> $u undangan dari KelolaUndangan
     */
    private function kabarUndangan(ServerRequestInterface $request, User $admin, Sesi $sesi, Organisasi $o, array $u, bool $ulang): ResponseInterface
    {
        $alamat = $this->alamatDetail($o);
        $email  = $u['email'];
        $batas  = Tampil::tanggal(Tampil::hari($u['kedaluwarsa_pada'], $this->zona));
        $awal   = $ulang ? "Undangan untuk {$email} dikirim ulang" : "Undangan untuk {$email} dibuat";
        $akhir  = " Ia menjadi anggota setelah menerimanya (paling lambat {$batas}).";

        // Akun yang dibuat untuk undangan ini dan belum pernah masuk: kirim tautan membuat kata sandi.
        if ($u['akun_baru'] && $this->undangan->belumPernahMasuk($u['user_id'])) {
            $gagal = $this->bisaUndang() ? $this->kirimBuatSandi($request, $admin, $o, $u) : 'pengiriman email belum diaktifkan';

            return $gagal === null
                ? $this->alihkan($sesi, $alamat, "{$awal}. Akunnya baru: tautan membuat kata sandi sudah dikirim ke emailnya (berlaku 48 jam).{$akhir}")
                : $this->alihkan($sesi, $alamat, null, "{$awal}, tetapi email membuat kata sandi gagal dikirim ({$gagal}). Tekan Kirim ulang pada undangan itu.");
        }

        if ($this->suratOrganisasi === null || $this->surat === null || ! $this->suratOrganisasi->aktif()) {
            return $this->alihkan($sesi, $alamat, "{$awal}. Email tidak aktif di server ini, jadi ia melihat undangannya di lonceng dan halaman Organisasi saat masuk.{$akhir}");
        }

        try {
            $this->suratOrganisasi->kirimUndangan(
                $email,
                $u['nama'],
                $o->nama,
                $admin->nama,
                strtolower(KelolaOrganisasi::LABEL_PERAN[$u['peran']] ?? $u['peran']),
                $this->namaWebsite,
                $this->surat->alamatLengkap($request, $this->alamat),
                $batas,
                $u['berakhir'] !== null ? Tampil::tanggal($u['berakhir']) : null,
            );
        } catch (GagalKirim $e) {
            return $this->alihkan($sesi, $alamat, "{$awal}, tetapi emailnya gagal dikirim ({$e->getMessage()}). Ia tetap melihat undangannya di lonceng dan halaman Organisasi saat masuk.{$akhir}");
        }

        return $this->alihkan($sesi, $alamat, "{$awal} dan emailnya sudah dikirim.{$akhir}");
    }

    /**
     * Mengirim tautan membuat kata sandi (undangan adems/dapur-user) ke akun baru.
     *
     * @param array<string, mixed> $u
     * @return string|null pesan kegagalan, atau null bila terkirim
     */
    private function kirimBuatSandi(ServerRequestInterface $request, User $admin, Organisasi $o, array $u): ?string
    {
        assert($this->token !== null && $this->surat !== null);
        $user = $this->daftarUser->cariId($u['user_id']);
        if ($user === null) {
            return 'akun tidak ditemukan';
        }
        $token = $this->token->buat($user->id, TokenUser::UNDANGAN, $u['email']);
        try {
            $this->surat->kirimUndangan(
                $user,
                $this->surat->alamatLengkap($request, $this->alamatAturSandi, ['token' => $token]),
                $admin->nama,
                $this->namaWebsite !== '' ? "{$o->nama} di {$this->namaWebsite}" : $o->nama,
                $u['email'],
            );
        } catch (GagalKirim $e) {
            return $e->getMessage();
        }
        if ($this->riwayatAkun !== null && $this->riwayatAkun->tersedia()) {
            $this->riwayatAkun->catat(RiwayatAkun::UNDANG, $admin->id, $user->id, $this->lingkup, 'email', self::ip($request));
        }

        return null;
    }

    /** Email yang belum terdaftar bisa dibuatkan akun dan dikirimi tautan membuat kata sandi. */
    private function bisaUndang(): bool
    {
        return $this->token !== null && $this->surat !== null && $this->alamatAturSandi !== '' && $this->token->tersedia() && $this->surat->aktif();
    }

    /**
     * Anggota sasaran dari isian 'user' (kode akun).
     *
     * @param array<mixed> $isi
     * @throws GagalOrganisasi
     */
    private function sasaran(array $isi): User
    {
        $kode = self::teks($isi, 'user');
        $user = DaftarUser::kodeSah($kode) ? $this->daftarUser->cariKode($kode) : null;

        return $user ?? throw new GagalOrganisasi('User tidak ditemukan.');
    }

    /**
     * @param array<mixed> $isi
     * @return list<string>
     */
    private static function daftarTeks(array $isi, string $kunci): array
    {
        return array_values(array_filter((array) ($isi[$kunci] ?? []), 'is_string'));
    }

    /**
     * @param array<mixed> $isi
     * @return array<string, string>
     */
    private static function petaTeks(array $isi, string $kunci): array
    {
        $hasil = [];
        foreach ((array) ($isi[$kunci] ?? []) as $nama => $nilai) {
            if (is_string($nama) && is_string($nilai)) {
                $hasil[$nama] = trim($nilai);
            }
        }

        return $hasil;
    }
}
