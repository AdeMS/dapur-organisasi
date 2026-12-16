<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Dashboard\Pengaturan;
use AdeMS\Dapur\Organisasi\ConfigProvider;
use AdeMS\Dapur\Organisasi\Handler\AksesHandler;
use AdeMS\Dapur\Organisasi\Notifikasi\SumberOrganisasi;
use PHPUnit\Framework\TestCase;

/** Yang didaftarkan modul ini ke dashboard harus diterima dashboard (nama yang tidak sah dilewati diam-diam). */
final class ConfigProviderTest extends TestCase
{
    public function testHalamanDanLoncengDiterimaDashboard(): void
    {
        $config     = (new ConfigProvider())();
        $pengaturan = new Pengaturan($config['dashboard']);

        $rute = array_column($pengaturan->halaman, 'handler', 'rute');
        self::assertSame(['organisasi.logo', 'organisasi.akses', 'organisasi.hubungan', 'organisasi.peran', 'organisasi.detail', 'organisasi.daftar'], array_keys($rute));
        self::assertSame(AksesHandler::class, $rute['organisasi.akses']);
        self::assertSame(['GET'], array_column($pengaturan->halaman, 'metode', 'rute')['organisasi.akses'], 'halaman akses hanya membaca');

        self::assertSame([SumberOrganisasi::class], array_column($pengaturan->notifikasi, 'kelas'));
        self::assertSame('organisasi.kabar', $pengaturan->notifikasi[0]['nama']);

        foreach ($config['dependencies']['factories'] as $layanan => $pabrik) {
            self::assertTrue(class_exists($layanan) || interface_exists($layanan), "layanan {$layanan} harus ada");
        }
    }
}
