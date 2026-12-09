<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use RuntimeException;

/** Permintaan yang ditolak aturan organisasi (pesannya aman ditampilkan ke user). */
final class GagalOrganisasi extends RuntimeException
{
}
