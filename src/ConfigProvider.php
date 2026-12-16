<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Dashboard\KepalaMenu;
use AdeMS\Dapur\Dashboard\PenjagaIzin;
use AdeMS\Dapur\Organisasi\Handler\AksesHandler;
use AdeMS\Dapur\Organisasi\Handler\HubunganHandler;
use AdeMS\Dapur\Organisasi\Handler\LogoHandler;
use AdeMS\Dapur\Organisasi\Handler\OrganisasiDetailHandler;
use AdeMS\Dapur\Organisasi\Handler\OrganisasiHandler;
use AdeMS\Dapur\Organisasi\Handler\PeranHandler;
use AdeMS\Dapur\Organisasi\Notifikasi\SumberOrganisasi;

/**
 * Organisasi (perusahaan) sebagai modul Dapur. Cantumkan SESUDAH ConfigProvider dashboard pada 'modul' di
 * config/website.php (atau config/modul.local.php di inti):
 *
 *     'modul' => [
 *         AdeMS\Dapur\Dashboard\ConfigProvider::class,
 *         AdeMS\Dapur\Organisasi\ConfigProvider::class,
 *     ],
 *
 * Halaman Organisasi didaftarkan ke dashboard lewat 'dashboard' => ['halaman' => ...], jadi wajib login. Modul lain
 * mendaftarkan izin dan perannya di 'organisasi' => ['izin' => ..., 'peran' => ...] (lihat DaftarIzin), dan akses yang
 * bisa diberikan ke organisasi lain di 'organisasi' => ['hubungan' => ...] (lihat DaftarHubungan).
 *
 * Undangan yang menunggu jawaban, jawaban atas undangan, dan keanggotaan yang segera berakhir masuk ke lonceng
 * dashboard lewat 'dashboard' => ['notifikasi' => ...].
 */
final class ConfigProvider
{
    /** @return array<string, mixed> */
    public function __invoke(): array
    {
        $menu = ['label' => 'Organisasi', 'ikon' => 'buildings', 'kelompok' => 'Pengaturan', 'urutan' => 105];

        return [
            // Izin modul ini sendiri, untuk mengurus organisasi tanpa menjadi Admin Organisasi (lihat Wewenang).
            'organisasi'   => [
                'izin'  => [
                    Wewenang::ANGGOTA_KELOLA => ['label' => 'Kelola anggota', 'keterangan' => 'Mengundang, menangguhkan, dan mengeluarkan anggota, serta mengatur masa berlaku dan perannya'],
                    Wewenang::RIWAYAT_LIHAT  => ['label' => 'Lihat riwayat', 'keterangan' => 'Melihat riwayat organisasi dan Siapa boleh apa'],
                    Wewenang::DATA_UBAH      => ['label' => 'Ubah data organisasi', 'keterangan' => 'Mengubah nama, inisial, dan logo organisasi'],
                    Wewenang::HUBUNGAN_KELOLA => ['label' => 'Kelola hubungan', 'keterangan' => 'Memberi organisasi lain akses melihat data, dan menjawab akses yang diberikan organisasi lain'],
                ],
                'peran' => [
                    Wewenang::STAFF => [
                        'label'      => 'Staff Administrasi',
                        'modul'      => 'Organisasi',
                        'izin'       => [Wewenang::ANGGOTA_KELOLA, Wewenang::RIWAYAT_LIHAT],
                        'keterangan' => 'Mengurus anggota dan melihat riwayat, tanpa kuasa Admin Organisasi. Hanya bisa memberi peran yang izinnya juga ia miliki',
                    ],
                ],
            ],
            'dashboard'    => [
                'notifikasi' => [
                    ['nama' => 'organisasi.kabar', 'label' => 'Organisasi', 'ikon' => 'buildings', 'kelas' => SumberOrganisasi::class, 'urutan' => 15],
                ],
                'halaman' => [
                    ['rute' => 'organisasi.logo', 'jalur' => PabrikLayanan::JALUR_LOGO . '/{kode:' . LogoOrganisasi::POLA_KODE . '}', 'handler' => LogoHandler::class],
                    ['rute' => 'organisasi.akses', 'jalur' => PabrikLayanan::JALUR . '/{kode:[0-9A-Za-z]{22}}/akses', 'handler' => AksesHandler::class],
                    ['rute' => 'organisasi.hubungan', 'jalur' => PabrikLayanan::JALUR . '/{kode:[0-9A-Za-z]{22}}/hubungan', 'handler' => HubunganHandler::class, 'metode' => ['GET', 'POST']],
                    ['rute' => 'organisasi.peran', 'jalur' => PabrikLayanan::JALUR . '/{kode:[0-9A-Za-z]{22}}/peran', 'handler' => PeranHandler::class, 'metode' => ['GET', 'POST']],
                    ['rute' => 'organisasi.detail', 'jalur' => PabrikLayanan::JALUR . '/{kode:[0-9A-Za-z]{22}}', 'handler' => OrganisasiDetailHandler::class, 'metode' => ['GET', 'POST']],
                    ['rute' => 'organisasi.daftar', 'jalur' => PabrikLayanan::JALUR, 'handler' => OrganisasiHandler::class, 'metode' => ['GET', 'POST'], 'menu' => $menu],
                ],
            ],
            'dapur'        => ['skema' => [OrganisasiSkema::class]],
            'templates'    => ['paths' => ['organisasi' => [dirname(__DIR__) . '/templates']]],
            'dependencies' => [
                'factories' => array_fill_keys([
                    NamaTabel::class,
                    DaftarIzin::class,
                    KelolaOrganisasi::class,
                    KelolaUndangan::class,
                    SuratOrganisasi::class,
                    SumberOrganisasi::class,
                    Izin::class,
                    OrganisasiAktif::class,
                    OrganisasiHandler::class,
                    OrganisasiDetailHandler::class,
                    AksesHandler::class,
                    PeranHandler::class,
                    KelolaPeran::class,
                    DaftarHubungan::class,
                    KelolaHubungan::class,
                    HubunganHandler::class,
                    LogoOrganisasi::class,
                    LogoHandler::class,
                    // Organisasi yang sedang dipakai di bagian atas menu samping.
                    KepalaMenu::class,
                    // Kunci 'izin' pada halaman dan menu dashboard dijawab oleh organisasi yang sedang dipakai user.
                    PenjagaIzin::class,
                ], PabrikLayanan::class),
            ],
        ];
    }
}
