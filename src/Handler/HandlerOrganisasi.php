<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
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

    /** Admin website ini (admin web atau admin super): boleh membuat organisasi dan mengelola semua organisasi. */
    protected function adminWebsite(ServerRequestInterface $request): bool
    {
        return DaftarUser::peranAdmin($request->getAttribute(WajibMasukMiddleware::ATRIBUT_PERAN));
    }

    /** Boleh mengubah organisasi ini: admin organisasi atau admin website. */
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
        try {
            return (new \DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone($this->zona)->format('Y-m-d H:i');
        } catch (\Exception) {
            return $utc;
        }
    }
}
