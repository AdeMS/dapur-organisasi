<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Email\GagalKirim;
use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\User\BatasanDomain;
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
 * Detail satu organisasi (/organisasi/<kode>): data organisasi, anggota beserta peran dasar dan peran modulnya, dan
 * riwayat. Bisa dibuka anggotanya dan admin website; diubah oleh admin organisasi dan admin website.
 *
 * Menambah anggota memakai email:
 * - akun yang sudah ada langsung menjadi anggota; bila belum punya akses ke website ini, akses sebagai anggota website
 *   diberikan sekalian (tercatat di riwayat akun);
 * - email yang belum terdaftar dibuatkan akun lalu dikirimi undangan (tautan membuat kata sandi, 48 jam). Bila
 *   pengiriman email belum diaktifkan, penambahan ditolak dan admin website diminta membuat akunnya di halaman User.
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
        private readonly ?RiwayatAkun $riwayatAkun = null,
        private readonly ?TokenUser $token = null,
        private readonly ?SuratUser $surat = null,
        private readonly BatasanDomain $domain = new BatasanDomain(),
        private readonly string $namaWebsite = '',
        /** Alamat halaman membuat kata sandi dari tautan undangan (Pintu::alamatAturSandi()). */
        private readonly string $alamatAturSandi = '',
    ) {
        parent::__construct($kelola, $izin, $aktif, $penyaji, $lingkup, $alamat, $zona, $daftarUser);
    }

    protected function tampil(ServerRequestInterface $request, User $user, Sesi $sesi, array $pesan, array $form = [], int $status = 200): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o)) {
            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamat], 404);
        }

        $kelola  = $this->bolehKelola($request, $user, $o);
        $anggota = array_map(fn (array $a): array => $a + [
            'diriSendiri' => $a['user_id'] === $user->id,
            'sejakTampil' => $this->waktu($a['sejak']),
        ], $this->kelola->anggota($o->id));

        return $this->penyaji->halaman(self::TEMPLATE, $request, $pesan + $form + [
            'organisasi'    => $o,
            'anggota'       => $anggota,
            'riwayat'       => $kelola ? array_map(fn (array $r): array => ['waktuTampil' => $this->waktu($r['waktu'])] + $r, $this->kelola->riwayat($o->id)) : [],
            'bolehKelola'   => $kelola,
            'adminWebsite'  => $this->adminWebsite($request),
            'peranModul'    => $this->kelola->daftarIzin()->peranPerModul(),
            'labelPeran'    => KelolaOrganisasi::LABEL_PERAN,
            'izinSaya'      => $this->izin->izinUser($user->id, $o),
            'bisaUndang'    => $this->bisaUndang(),
            'alamat'        => $this->alamat,
            'alamatDetail'  => $this->alamatDetail($o),
            'kodeAktif'     => $this->aktif->untuk($sesi, $user->id, $this->lingkup)['organisasi']->kode ?? null,
            'formEmail'     => '',
            'formNama'      => '',
            'formPeran'     => KelolaOrganisasi::PERAN_ANGGOTA,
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

        $ip = self::ip($request);
        try {
            switch ($isi['aksi'] ?? null) {
                case 'ubah':
                    $this->kelola->ubah($o, self::teks($isi, 'nama'), self::teks($isi, 'nama_singkat'), self::teks($isi, 'inisial'), $user->id, $ip);

                    return $this->alihkan($sesi, $this->alamatDetail($o), 'Data organisasi disimpan.');

                case 'aktif':
                    if (! $this->adminWebsite($request)) {
                        return new EmptyResponse(403);
                    }
                    $aktif = ($isi['aktif'] ?? '') === '1';
                    $this->kelola->aturAktif($o, $aktif, $user->id, $ip);

                    return $this->alihkan($sesi, $this->alamatDetail($o), $aktif ? 'Organisasi diaktifkan.' : 'Organisasi dinonaktifkan. Anggotanya tidak bisa memakainya sampai diaktifkan lagi.');

                case 'tambah':
                    return $this->tambah($request, $user, $sesi, $o, $isi);

                case 'peran':
                    $sasaran = $this->sasaran($isi);
                    $this->kelola->ubahPeran($o, $sasaran->id, self::teks($isi, 'peran'), $user->id, $ip);

                    return $this->alihkan($sesi, $this->alamatDetail($o), "Peran {$sasaran->nama} diubah.");

                case 'peran_modul':
                    $sasaran = $this->sasaran($isi);
                    $peran   = array_values(array_filter((array) ($isi['peran_modul'] ?? []), 'is_string'));
                    $this->kelola->aturPeranModul($o, $sasaran->id, $peran, $user->id, $ip);

                    return $this->alihkan($sesi, $this->alamatDetail($o), "Peran modul {$sasaran->nama} disimpan.");

                case 'keluarkan':
                    $sasaran = $this->sasaran($isi);
                    $this->kelola->keluarkan($o, $sasaran->id, $user->id, $ip);

                    return $this->alihkan($sesi, $this->alamatDetail($o), "{$sasaran->nama} dikeluarkan dari organisasi.");

                default:
                    return new EmptyResponse(400);
            }
        } catch (GagalOrganisasi $e) {
            return $this->alihkan($sesi, $this->alamatDetail($o), null, $e->getMessage());
        }
    }

    /** @param array<mixed> $isi */
    private function tambah(ServerRequestInterface $request, User $admin, Sesi $sesi, Organisasi $o, array $isi): ResponseInterface
    {
        $email = DaftarUser::normalkanEmail(self::teks($isi, 'email'));
        $nama  = self::teks($isi, 'nama');
        $peran = self::teks($isi, 'peran');
        $form  = ['formEmail' => $email, 'formNama' => $nama, 'formPeran' => $peran];
        $galat = fn (string $pesan, int $status = 422): ResponseInterface => $this->tampil($request, $admin, $sesi, ['pesan' => null, 'galat' => $pesan], $form, $status);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > self::PANJANG_EMAIL_MAKS) {
            return $galat('Email tidak sah.');
        }
        if (! in_array($peran, KelolaOrganisasi::PERAN, true)) {
            return $galat('Peran tidak dikenal.');
        }

        $ip     = self::ip($request);
        $user   = $this->daftarUser->cariEmail($email);
        $undang = false;

        if ($user === null) {
            if (! $this->bisaUndang()) {
                return $galat("Belum ada akun dengan email {$email}, dan undangan tidak bisa dikirim karena pengiriman email belum diaktifkan. Minta admin website membuat akunnya di halaman User.");
            }
            if (! $this->domain->cocok($email)) {
                return $galat('Website ini hanya menerima email ' . $this->domain->teks() . '.');
            }
            if ($nama === '' || mb_strlen($nama, 'UTF-8') > self::PANJANG_NAMA_MAKS || preg_match('/[\x00-\x1f\x7f]/u', $nama) !== 0) {
                return $galat(sprintf('Belum ada akun dengan email %s. Isi namanya (paling panjang %d karakter) agar akun dibuat dan undangan dikirim.', $email, self::PANJANG_NAMA_MAKS));
            }

            $id = $this->daftarUser->buat($email, $nama, KataSandiSementara::buat());
            $this->daftarUser->tambahAkses($id, $this->lingkup, DaftarUser::PERAN_ANGGOTA);
            $this->catatAkun(RiwayatAkun::BUAT_USER, $admin, $id, $nama, $ip);
            $this->catatAkun(RiwayatAkun::BERI_AKSES, $admin, $id, 'peran anggota (organisasi ' . $o->nama . ')', $ip);
            $user   = $this->daftarUser->cariId($id);
            $undang = true;
            assert($user !== null);
        } elseif ($this->daftarUser->peran($user->id, $this->lingkup) === null) {
            if (! $this->domain->cocok($email)) {
                return $galat('Website ini hanya menerima email ' . $this->domain->teks() . '.');
            }
            $this->daftarUser->tambahAkses($user->id, $this->lingkup, DaftarUser::PERAN_ANGGOTA, $email);
            $this->catatAkun(RiwayatAkun::BERI_AKSES, $admin, $user->id, 'peran anggota (organisasi ' . $o->nama . ')', $ip);
        }

        try {
            $this->kelola->tambahAnggota($o, $user->id, $peran, $admin->id, $ip);
        } catch (GagalOrganisasi $e) {
            return $galat($e->getMessage());
        }

        if (! $undang) {
            return $this->alihkan($sesi, $this->alamatDetail($o), "{$email} ditambahkan sebagai " . strtolower(KelolaOrganisasi::LABEL_PERAN[$peran]) . '.');
        }

        $gagal = $this->kirimUndangan($request, $admin, $user, $email, $ip);

        return $gagal === null
            ? $this->alihkan($sesi, $this->alamatDetail($o), "Akun {$email} dibuat dan undangan sudah dikirim. Tautan di dalamnya berlaku 48 jam.")
            : $this->alihkan($sesi, $this->alamatDetail($o), null, "Akun {$email} dibuat, tetapi undangan gagal dikirim ({$gagal}). Kirim ulang undangan dari halaman User.");
    }

    private function kirimUndangan(ServerRequestInterface $request, User $admin, User $user, string $email, string $ip): ?string
    {
        assert($this->token !== null && $this->surat !== null);
        $token = $this->token->buat($user->id, TokenUser::UNDANGAN, $email);
        try {
            $this->surat->kirimUndangan(
                $user,
                $this->surat->alamatLengkap($request, $this->alamatAturSandi, ['token' => $token]),
                $admin->nama,
                $this->namaWebsite,
                $email,
            );
        } catch (GagalKirim $e) {
            return $e->getMessage();
        }
        $this->catatAkun(RiwayatAkun::UNDANG, $admin, $user->id, 'email', $ip);

        return null;
    }

    private function bisaUndang(): bool
    {
        return $this->token !== null && $this->surat !== null && $this->alamatAturSandi !== '' && $this->token->tersedia() && $this->surat->aktif();
    }

    private function catatAkun(string $peristiwa, User $pelaku, int $sasaranId, string $keterangan, string $ip): void
    {
        if ($this->riwayatAkun !== null && $this->riwayatAkun->tersedia()) {
            $this->riwayatAkun->catat($peristiwa, $pelaku->id, $sasaranId, $this->lingkup, $keterangan, $ip);
        }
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

    private function organisasi(ServerRequestInterface $request): ?Organisasi
    {
        $kode = $request->getAttribute('kode');

        return is_string($kode) ? $this->kelola->cariKode($this->lingkup, $kode) : null;
    }

    /** Anggota aktif organisasi ini, atau admin website. Organisasi nonaktif hanya terlihat oleh admin website. */
    private function bolehLihat(ServerRequestInterface $request, User $user, Organisasi $o): bool
    {
        if ($this->adminWebsite($request)) {
            return true;
        }
        $a = $o->aktif ? $this->kelola->keanggotaan($o->id, $user->id) : null;

        return $a !== null && $a['aktif'];
    }
}
