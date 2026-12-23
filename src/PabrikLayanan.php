<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Dashboard\KepalaMenu;
use AdeMS\Dapur\Dashboard\PenjagaIzin;
use AdeMS\Dapur\Dashboard\Pengaturan as PengaturanDashboard;
use AdeMS\Dapur\Database\PabrikPemasang;
use AdeMS\Dapur\Email\PengirimEmail;
use AdeMS\Dapur\Email\SuratTemplat;
use AdeMS\Dapur\Organisasi\Handler\AksesHandler;
use AdeMS\Dapur\Organisasi\Handler\HubunganHandler;
use AdeMS\Dapur\Organisasi\Handler\LogoHandler;
use AdeMS\Dapur\Organisasi\Handler\OrganisasiDetailHandler;
use AdeMS\Dapur\Organisasi\Handler\OrganisasiHandler;
use AdeMS\Dapur\Organisasi\Handler\PeranHandler;
use AdeMS\Dapur\Organisasi\Notifikasi\SumberOrganisasi;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\Konteks;
use AdeMS\Dapur\User\PabrikLayanan as PabrikUser;
use AdeMS\Dapur\User\Pengaturan as PengaturanUser;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\RiwayatAkun;
use AdeMS\Dapur\User\SuratUser;
use AdeMS\Dapur\User\TokenUser;
use Laminas\Db\Adapter\Adapter;
use Psr\Container\ContainerInterface;

/** Pabrik semua layanan dapur-organisasi. */
final class PabrikLayanan
{
    /** Akhiran alamat halaman organisasi di bawah alamat dasar dashboard. */
    public const JALUR = '/organisasi';

    /** Akhiran alamat gambar logo; kodenya ditulis sesudahnya. */
    public const JALUR_LOGO = self::JALUR . '/logo';

    public function __invoke(ContainerInterface $c, string $nama): object
    {
        return match ($nama) {
            NamaTabel::class        => new NamaTabel(PabrikPemasang::awalan($c->get('config'))),
            DaftarIzin::class       => new DaftarIzin((array) ($c->get('config')['organisasi'] ?? [])),
            KelolaOrganisasi::class => new KelolaOrganisasi(
                $c->get(Adapter::class),
                $c->get(NamaTabel::class),
                $c->get(DaftarIzin::class),
                // Tanggal berakhir dihitung menurut zona waktu website.
                $c->get(PengaturanUser::class)->zonaWaktu,
            ),
            KelolaUndangan::class   => new KelolaUndangan(
                $c->get(Adapter::class),
                $c->get(NamaTabel::class),
                $c->get(KelolaOrganisasi::class),
                $c->get(DaftarUser::class),
                $c->has(RiwayatAkun::class) ? $c->get(RiwayatAkun::class) : null,
                $c->get(PengaturanUser::class)->domainEmail,
            ),
            SuratOrganisasi::class  => new SuratOrganisasi($c->get(PengirimEmail::class), $c->get(SuratTemplat::class)),
            SumberOrganisasi::class => new SumberOrganisasi(
                $c->get(KelolaOrganisasi::class),
                $c->get(KelolaUndangan::class),
                Konteks::lingkup(),
                $c->get(PengaturanDashboard::class)->rute(self::JALUR),
                $c->get(PengaturanUser::class)->zonaWaktu,
                $c->get(KelolaHubungan::class),
            ),
            Izin::class             => new Izin($c->get(KelolaOrganisasi::class)),
            OrganisasiAktif::class  => new OrganisasiAktif($c->get(KelolaOrganisasi::class)),
            OrganisasiHandler::class => new OrganisasiHandler(...self::dasar($c)),
            KelolaPeran::class       => new KelolaPeran($c->get(Adapter::class), $c->get(NamaTabel::class), $c->get(KelolaOrganisasi::class)),
            PenjagaIzin::class       => new PenjagaIzinOrganisasi($c->get(KelolaOrganisasi::class), $c->get(Izin::class), $c->get(OrganisasiAktif::class), Konteks::lingkup()),
            PeranHandler::class      => new PeranHandler(...self::dasar($c), ...[$c->get(KelolaPeran::class)]),
            DaftarHubungan::class    => new DaftarHubungan((array) ($c->get('config')['organisasi']['hubungan'] ?? [])),
            KelolaHubungan::class    => new KelolaHubungan(
                $c->get(Adapter::class),
                $c->get(NamaTabel::class),
                $c->get(KelolaOrganisasi::class),
                $c->get(Izin::class),
                $c->get(DaftarHubungan::class),
                static fn (string $modul): CakupanHubungan => $c->get($c->get(DaftarHubungan::class)->modul[$modul]['cakupan']),
            ),
            HubunganHandler::class   => new HubunganHandler(...self::dasar($c), ...[$c->get(KelolaHubungan::class)]),
            LogoOrganisasi::class    => new LogoOrganisasi(self::folderLogo($c)),
            LogoHandler::class       => new LogoHandler($c->get(KelolaOrganisasi::class), $c->get(LogoOrganisasi::class), Konteks::lingkup()),
            KepalaMenu::class        => new KepalaMenuOrganisasi(
                $c->get(KelolaOrganisasi::class),
                $c->get(OrganisasiAktif::class),
                $c->get(PengaturanDashboard::class),
                Konteks::lingkup(),
                $c->get(PengaturanDashboard::class)->rute(self::JALUR),
            ),
            AksesHandler::class      => new AksesHandler(...self::dasar($c), ...[$c->get(KelolaHubungan::class), self::batasan($c)]),
            OrganisasiDetailHandler::class => new OrganisasiDetailHandler(
                ...self::dasar($c),
                ...[
                    $c->has(RiwayatAkun::class) ? $c->get(RiwayatAkun::class) : null,
                    $c->has(TokenUser::class) ? $c->get(TokenUser::class) : null,
                    $c->has(SuratUser::class) ? $c->get(SuratUser::class) : null,
                    PabrikUser::namaWebsite($c),
                    $c->get(PengaturanDashboard::class)->pintu(Konteks::lingkup())->alamatAturSandi(),
                    $c->has(PengirimEmail::class) && $c->has(SuratTemplat::class) ? $c->get(SuratOrganisasi::class) : null,
                    $c->get(LogoOrganisasi::class),
                    $c->get(KelolaHubungan::class),
                ],
            ),
        };
    }

    private static function folderLogo(ContainerInterface $c): string
    {
        $folder = $c->get('config')['organisasi']['folder_logo'] ?? null;

        return is_string($folder) && $folder !== '' ? rtrim($folder, '/') : Konteks::folderInti() . '/data/upload/organisasi';
    }

    /**
     * Batasan anggota dari modul ('organisasi' => ['batasan' => ...], lihat BatasanAnggota). Kelasnya baru diambil dari
     * container saat halaman "Siapa boleh apa" dibuka; pendaftaran yang tidak lengkap dilewati.
     *
     * @return array<string, array{label: string, sumber: \Closure(): BatasanAnggota}>
     */
    public static function batasan(ContainerInterface $c): array
    {
        $hasil = [];
        foreach ((array) ($c->get('config')['organisasi']['batasan'] ?? []) as $nama => $b) {
            $kelas = is_array($b) ? ($b['kelas'] ?? null) : null;
            if (! is_string($nama) || ! is_string($kelas) || ! is_a($kelas, BatasanAnggota::class, true)) {
                continue;
            }
            $hasil[$nama] = [
                'label'  => is_string($b['label'] ?? null) && $b['label'] !== '' ? $b['label'] : ucfirst($nama),
                'sumber' => static fn (): BatasanAnggota => $c->get($kelas),
            ];
        }

        return $hasil;
    }

    /** @return list<mixed> argumen bersama handler organisasi */
    private static function dasar(ContainerInterface $c): array
    {
        return [
            $c->get(KelolaOrganisasi::class),
            $c->get(Izin::class),
            $c->get(OrganisasiAktif::class),
            $c->get(PenyajiHalaman::class),
            Konteks::lingkup(),
            $c->get(PengaturanDashboard::class)->rute(self::JALUR),
            $c->get(PengaturanUser::class)->zonaWaktu,
            $c->get(DaftarUser::class),
            $c->get(KelolaUndangan::class),
        ];
    }
}
