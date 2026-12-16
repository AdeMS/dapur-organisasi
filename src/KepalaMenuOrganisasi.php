<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Dashboard\KepalaMenu;
use AdeMS\Dapur\Dashboard\Pengaturan as PengaturanDashboard;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use Mezzio\Router\RouteResult;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Organisasi yang sedang dipakai di bagian atas menu samping, dengan pilihan menggantinya bila user menjadi anggota
 * beberapa organisasi. Tidak tampil bagi yang belum punya organisasi.
 */
final class KepalaMenuOrganisasi implements KepalaMenu
{
    public const TEMPLATE = 'organisasi::kepala-menu';

    public function __construct(
        private readonly KelolaOrganisasi $kelola,
        private readonly OrganisasiAktif $aktif,
        private readonly PengaturanDashboard $dashboard,
        private readonly string $lingkup,
        /** Alamat halaman daftar organisasi. */
        private readonly string $alamat,
    ) {
    }

    public function kepala(ServerRequestInterface $request): ?array
    {
        $user = $request->getAttribute(User::class);
        $sesi = $request->getAttribute(Sesi::class);
        if (! $user instanceof User || ! $sesi instanceof Sesi || ! $this->kelola->tersedia()) {
            return null;
        }
        $milik = $this->kelola->untukUser($user->id, $this->lingkup);
        if ($milik === []) {
            return null;
        }
        $pilih = $this->aktif->dari($milik, $sesi);

        return ['template' => self::TEMPLATE, 'data' => [
            'aktif'   => $pilih['organisasi'],
            'lain'    => array_values(array_filter(array_column($milik, 'organisasi'), static fn (Organisasi $o): bool => $o->kode !== $pilih['organisasi']->kode)),
            'alamat'  => $this->alamat,
            'kembali' => $this->kembali($request),
        ]];
    }

    /**
     * Sesudah berganti, user kembali ke halaman menu yang sama. Halaman satu data (mis. detail aset) milik organisasi
     * lama, jadi dari sana ia kembali ke halaman menu teratas.
     */
    private function kembali(ServerRequestInterface $request): string
    {
        $rute  = $request->getAttribute(RouteResult::class);
        $nama  = $rute instanceof RouteResult ? $rute->getMatchedRouteName() : false;
        $jalur = $request->getUri()->getPath();

        return in_array($nama, array_column($this->dashboard->menu, 'rute'), true) && str_starts_with($jalur, '/') ? $jalur : $this->dashboard->rute('/');
    }
}
