<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\LogoOrganisasi;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET <alamat dasar>/organisasi/logo/<kode>: logo organisasi (WebP). Wajib login; hanya logo yang dipakai organisasi di
 * website ini. Kodenya berganti setiap logo diganti, jadi boleh disimpan browser selamanya.
 */
final class LogoHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly KelolaOrganisasi $kelola,
        private readonly LogoOrganisasi $logo,
        private readonly string $lingkup,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $kode = (string) $request->getAttribute('kode');
        $file = $this->logo->file($kode);
        if ($file === null || ! $this->kelola->logoDipakai($this->lingkup, $kode)) {
            return new EmptyResponse(404, ['Cache-Control' => 'no-store']);
        }

        return new Response(new Stream($file, 'r'), 200, [
            'Content-Type'           => 'image/webp',
            'Content-Length'         => (string) filesize($file),
            'Cache-Control'          => 'private, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
