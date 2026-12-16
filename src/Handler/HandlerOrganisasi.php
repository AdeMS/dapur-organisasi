<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\Tampil;
use AdeMS\Dapur\Organisasi\Wewenang;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Middleware\WajibMasukMiddleware;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\TokenCsrf;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Bagian yang sama untuk halaman organisasi: tabel sudah dipasang, user yang masuk, token CSRF, pesan sesudah menyimpan
 * (disimpan di session dan tampil sekali), dan siapa yang boleh mengelola.
 *
 * Halaman dipasang lewat dashboard ('dashboard' => ['halaman' => ...]), jadi sudah melewati WajibMasuk: atribut User,
 * Sesi, dan peran user di website ini selalu ada.
 */
abstract class HandlerOrganisasi implements RequestHandlerInterface
{
    public const SESI_PESAN = 'organisasi.pesan';
    public const SESI_GALAT = 'organisasi.galat';

    public function __construct(
        protected readonly KelolaOrganisasi $kelola,
        protected readonly Izin $izin,
        protected readonly OrganisasiAktif $aktif,
        protected readonly PenyajiHalaman $penyaji,
        /** Lingkup website ini: 'dashboard' di inti, atau domain website. */
        protected readonly string $lingkup,
        /** Alamat halaman daftar organisasi, mis. '/organisasi' atau '/dashboard/organisasi'. */
        protected readonly string $alamat,
        protected readonly DateTimeZone $zona,
        protected readonly DaftarUser $daftarUser,
        protected readonly KelolaUndangan $undangan,
    ) {
    }

    final public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (! $this->kelola->tersedia()) {
            return $this->penyaji->halaman('organisasi::belum-siap', $request, ['pesanBelumSiap' => KelolaOrganisasi::PESAN_BELUM_DIPASANG], 503);
        }

        $user = $request->getAttribute(User::class);
        $sesi = $request->getAttribute(Sesi::class);
        assert($user instanceof User && $sesi instanceof Sesi);

        if ($request->getMethod() === 'POST') {
            $isi = (array) $request->getParsedBody();
            if (! (new TokenCsrf($sesi))->sah($isi[TokenCsrf::FIELD] ?? null)) {
                return new EmptyResponse(400);
            }

            return $this->kirim($request, $user, $sesi, $isi);
        }

        $pesan = $sesi->ambil(self::SESI_PESAN);
        $galat = $sesi->ambil(self::SESI_GALAT);
        $sesi->hapus(self::SESI_PESAN);
        $sesi->hapus(self::SESI_GALAT);

        return $this->tampil($request, $user, $sesi, [
            'pesan' => is_string($pesan) ? $pesan : null,
            'galat' => is_string($galat) ? $galat : null,
        ]);
    }

    /** @param array{pesan: ?string, galat: ?string} $pesan */
    abstract protected function tampil(ServerRequestInterface $request, User $user, Sesi $sesi, array $pesan): ResponseInterface;

    /** @param array<mixed> $isi */
    abstract protected function kirim(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface;

    /** Admin website ini (admin website atau admin super): boleh membuat organisasi dan mengelola semua organisasi. */
    protected function adminWebsite(ServerRequestInterface $request): bool
    {
        return DaftarUser::peranAdmin($request->getAttribute(WajibMasukMiddleware::ATRIBUT_PERAN));
    }

    /** Yang boleh dilakukan user terhadap organisasi ini, menurut kedudukan dan izin 'organisasi.*'-nya. */
    protected function wewenang(ServerRequestInterface $request, User $user, Organisasi $o): Wewenang
    {
        return new Wewenang($user->id, $this->bolehKelola($request, $user, $o), $this->izin->izinUser($user->id, $o), $this->kelola->daftarIzin($o->id));
    }

    /**
     * Admin Website dan Admin Super yang juga bisa mengelola organisasi ini. Kuasanya dari website, bukan dari
     * keanggotaan, jadi mereka tidak tampil di daftar anggota; tanpa keterangan ini pengelola organisasi tidak tahu ada
     * orang lain yang bisa mengubah anggotanya.
     *
     * @return list<array{nama: string, label: string}>
     */
    protected function pengelolaWebsite(): array
    {
        $hasil = [];
        foreach ($this->daftarUser->userDiLingkup($this->lingkup) as $u) {
            if ($u['aktif'] && DaftarUser::peranAdmin($u['peran'])) {
                $hasil[] = ['nama' => $u['nama'], 'label' => DaftarUser::label($u['peran'])];
            }
        }
        usort($hasil, static fn (array $a, array $b): int => strcasecmp($a['nama'], $b['nama']));

        return $hasil;
    }

    /** Kuasa penuh atas organisasi ini: Admin Organisasi atau admin website. */
    protected function bolehKelola(ServerRequestInterface $request, User $user, Organisasi $o): bool
    {
        return $this->adminWebsite($request) || $this->izin->adalahAdmin($user->id, $o);
    }

    protected function alihkan(Sesi $sesi, string $alamat, ?string $pesan, ?string $galat = null): ResponseInterface
    {
        if ($pesan !== null) {
            $sesi->simpan(self::SESI_PESAN, $pesan);
        }
        if ($galat !== null) {
            $sesi->simpan(self::SESI_GALAT, $galat);
        }

        return new RedirectResponse($alamat);
    }

    protected function alamatDetail(Organisasi $o): string
    {
        return $this->alamat . '/' . rawurlencode($o->kode);
    }

    /** Halaman "Siapa boleh apa" sebuah organisasi. */
    protected function alamatAkses(Organisasi $o): string
    {
        return $this->alamatDetail($o) . '/akses';
    }

    /** Halaman peran bawaan dan peran buatan sebuah organisasi. */
    protected function alamatPeran(Organisasi $o): string
    {
        return $this->alamatDetail($o) . '/peran';
    }

    /** Halaman akses yang diberikan ke dan diterima dari organisasi lain. */
    protected function alamatHubungan(Organisasi $o): string
    {
        return $this->alamatDetail($o) . '/hubungan';
    }

    /** Organisasi dari kode di alamat, hanya bila terdaftar di website ini. */
    protected function organisasi(ServerRequestInterface $request): ?Organisasi
    {
        $kode = $request->getAttribute('kode');

        return is_string($kode) ? $this->kelola->cariKode($this->lingkup, $kode) : null;
    }

    /**
     * Boleh membuka organisasi ini: anggota yang keanggotaannya berlaku, atau admin website. Organisasi nonaktif hanya
     * terlihat oleh admin website.
     */
    protected function bolehLihat(ServerRequestInterface $request, User $user, Organisasi $o): bool
    {
        if ($this->adminWebsite($request)) {
            return true;
        }
        $a = $o->aktif ? $this->kelola->keanggotaan($o->id, $user->id) : null;

        return $a !== null && $a['berlaku'];
    }

    protected static function ip(ServerRequestInterface $request): string
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? '';

        return is_string($ip) ? $ip : '';
    }

    /** @param array<mixed> $isi */
    protected static function teks(array $isi, string $kunci): string
    {
        return is_string($isi[$kunci] ?? null) ? trim($isi[$kunci]) : '';
    }

    /** Waktu UTC dari database dalam zona waktu tampilan, 'Y-m-d H:i'. */
    protected function waktu(string $utc): string
    {
        return Tampil::waktu($utc, $this->zona);
    }

    /**
     * Undangan dengan tanggal siap tampil dan label perannya.
     *
     * @param array<string, mixed> $u hasil KelolaUndangan
     * @return array<string, mixed>
     */
    protected function tampilUndangan(array $u): array
    {
        $izin = $this->kelola->daftarIzinUntuk((int) $u['organisasi_id'], $u['peran_modul']);

        return $u + [
            'labelPeran'     => KelolaOrganisasi::LABEL_PERAN[$u['peran']] ?? $u['peran'],
            'labelModul'     => array_map($izin->labelPeran(...), $u['peran_modul']),
            'labelStatus'    => KelolaUndangan::LABEL_STATUS[$u['status']] ?? $u['status'],
            'dibuatTampil'   => $this->waktu($u['dibuat_pada']),
            'batasTampil'    => Tampil::tanggal(Tampil::hari($u['kedaluwarsa_pada'], $this->zona)),
            'berakhirTampil' => $u['berakhir'] !== null ? Tampil::tanggal($u['berakhir']) : null,
        ];
    }
}
