<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Dashboard\PenjagaIzin;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Menjawab kunci 'izin' pada halaman dan menu dashboard: user memiliki izin itu di organisasi yang sedang dipakainya.
 * User tanpa organisasi tidak memiliki izin apa pun.
 */
final class PenjagaIzinOrganisasi implements PenjagaIzin
{
    /** @var array<string, Organisasi|false> organisasi aktif per user dan pilihan session, selama satu permintaan */
    private array $organisasi = [];

    public function __construct(
        private readonly KelolaOrganisasi $kelola,
        private readonly Izin $izin,
        private readonly OrganisasiAktif $aktif,
        private readonly string $lingkup,
    ) {
    }

    public function boleh(ServerRequestInterface $request, string $izin): bool
    {
        $user = $request->getAttribute(User::class);
        $sesi = $request->getAttribute(Sesi::class);
        if (! $user instanceof User || ! $sesi instanceof Sesi || ! $this->kelola->tersedia()) {
            return false;
        }

        $pilih = $sesi->ambil(OrganisasiAktif::SESI);
        $o     = $this->organisasi[$user->id . ':' . (is_string($pilih) ? $pilih : '')]
            ??= $this->aktif->untuk($sesi, $user->id, $this->lingkup)['organisasi'] ?? false;

        return $o !== false && $this->izin->boleh($user->id, $o, $izin);
    }
}
