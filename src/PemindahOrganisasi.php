<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\User\Gabung\KonteksGabung;
use AdeMS\Dapur\User\Gabung\PemindahAkun;

/**
 * Memindahkan keanggotaan organisasi, undangan, dan pilihan sebagai pemakai akses dari organisasi lain saat dua akun digabungkan (adems/dapur-user 2.15).
 *
 * Organisasi yang hanya diikuti akun B pindah apa adanya. Bila keduanya anggota organisasi yang sama:
 * - keanggotaan yang sudah dikeluarkan tidak dihitung: yang dipakai adalah keanggotaan yang masih ada;
 * - peran organisasi yang lebih rendah dipakai, kecuali hasilnya membuat organisasi kehilangan admin tetap terakhirnya;
 * - ditangguhkan di salah satu akun = tetap ditangguhkan, dan tanggal berakhir yang lebih dekat dipakai, agar
 *   penggabungan tidak bisa dipakai untuk menghindari pembatasan;
 * - peran modul kedua akun disatukan.
 */
final class PemindahOrganisasi implements PemindahAkun
{
    public function nama(): string
    {
        return 'Organisasi';
    }

    public function tabel(): array
    {
        return ['organisasi_anggota', 'organisasi_undangan', 'organisasi_hubungan_anggota'];
    }

    public function alasanDitolak(KonteksGabung $k): ?string
    {
        return null;
    }

    public function ringkasan(KonteksGabung $k): array
    {
        $nama = array_column($k->baris(
            'SELECT o.nama FROM ' . $k->tabel('organisasi_anggota') . ' x JOIN ' . $k->tabel('organisasi') . ' o ON o.id = x.organisasi_id'
            . ' WHERE x.user_id = ? AND x.aktif = 1 ORDER BY o.nama',
            [$k->b->id],
        ), 'nama');

        return $nama === [] ? [] : ['Keanggotaan organisasi: ' . implode(', ', $nama) . '.'];
    }

    public function pindah(KonteksGabung $k): void
    {
        foreach ($k->baris('SELECT * FROM ' . $k->tabel('organisasi_anggota') . ' WHERE user_id = ? ORDER BY id', [$k->b->id]) as $b) {
            $this->pindahAnggota($k, $b);
        }

        if ($k->ada('organisasi_undangan')) {
            $this->pindahUndangan($k);
        }
        if ($k->ada('organisasi_hubungan_anggota')) {
            $this->pindahPemakai($k);
        }
    }

    /** @param array<string, mixed> $b baris keanggotaan akun B */
    private function pindahAnggota(KonteksGabung $k, array $b): void
    {
        $tabel = $k->tabel('organisasi_anggota');
        $peran = $k->tabel('organisasi_peran');
        $org   = (int) $b['organisasi_id'];
        $a     = $k->baris("SELECT * FROM {$tabel} WHERE organisasi_id = ? AND user_id = ?", [$org, $k->a->id])[0] ?? null;

        if ($a === null) {
            $k->jalankan("UPDATE {$tabel} SET user_id = ? WHERE id = ?", [$k->a->id, $b['id']]);
            if ((int) $b['aktif'] === 1) {
                $this->catat($k, $org, 'dipindah dari akun ' . $k->b->email);
            }

            return;
        }

        if ((int) $a['aktif'] !== 1 || (int) $b['aktif'] !== 1) {
            // Paling banyak satu yang masih anggota: pertahankan yang itu.
            $buang = (int) $a['aktif'] !== 1 && (int) $b['aktif'] === 1 ? $a : $b;
            $k->jalankan("DELETE FROM {$peran} WHERE anggota_id = ?", [$buang['id']]);
            $k->jalankan("DELETE FROM {$tabel} WHERE id = ?", [$buang['id']]);
            if ($buang === $a) {
                $k->jalankan("UPDATE {$tabel} SET user_id = ? WHERE id = ?", [$k->a->id, $b['id']]);
                $this->catat($k, $org, 'dipindah dari akun ' . $k->b->email);
            }

            return;
        }

        $this->satukanPeranModul($k, (int) $a['id'], (int) $b['id']);
        $hasil = [
            'peran' => $a['peran'] === KelolaOrganisasi::PERAN_ADMIN && $b['peran'] === KelolaOrganisasi::PERAN_ADMIN
                ? KelolaOrganisasi::PERAN_ADMIN
                : KelolaOrganisasi::PERAN_ANGGOTA,
        ];
        // Kolom masa berlaku dan penangguhan baru ada sejak 1.1.
        if (array_key_exists('berakhir', $a)) {
            $hasil['berakhir']          = self::terdekat($a['berakhir'], $b['berakhir']);
            $hasil['ditangguhkan_pada'] = $a['ditangguhkan_pada'] ?? $b['ditangguhkan_pada'];
        }
        if (! self::adminTetap($hasil) && (self::adminTetap($a) || self::adminTetap($b)) && ! $this->adaAdminLain($k, $org, [$a['id'], $b['id']])) {
            $hasil = array_replace($hasil, ['peran' => KelolaOrganisasi::PERAN_ADMIN], array_key_exists('berakhir', $a) ? ['berakhir' => null, 'ditangguhkan_pada' => null] : []);
        }

        $k->jalankan("DELETE FROM {$tabel} WHERE id = ?", [$b['id']]);
        $k->jalankan(
            "UPDATE {$tabel} SET " . implode(', ', array_map(static fn (string $n): string => "{$n} = ?", array_keys($hasil))) . ' WHERE id = ?',
            [...array_values($hasil), $a['id']],
        );
        $this->catat($k, $org, 'disatukan dengan akun ' . $k->b->email . ', peran ' . KelolaOrganisasi::LABEL_PERAN[$hasil['peran']]);
    }

    private function satukanPeranModul(KonteksGabung $k, int $a, int $b): void
    {
        $tabel  = $k->tabel('organisasi_peran');
        $milikA = array_column($k->baris("SELECT * FROM {$tabel} WHERE anggota_id = ?", [$a]), null, 'peran');
        foreach ($k->baris("SELECT * FROM {$tabel} WHERE anggota_id = ?", [$b]) as $p) {
            $lama = $milikA[$p['peran']] ?? null;
            if ($lama === null) {
                $k->jalankan("UPDATE {$tabel} SET anggota_id = ? WHERE anggota_id = ? AND peran = ?", [$a, $b, $p['peran']]);
            } elseif (array_key_exists('berakhir', $p)) {
                $k->jalankan("UPDATE {$tabel} SET berakhir = ? WHERE anggota_id = ? AND peran = ?", [self::terdekat($lama['berakhir'], $p['berakhir']), $a, $p['peran']]);
            }
        }
        $k->jalankan("DELETE FROM {$tabel} WHERE anggota_id = ?", [$b]);
    }

    /** Pilihan B sebagai pemakai akses dari organisasi lain pindah ke A, kecuali A sudah dipilih juga. */
    private function pindahPemakai(KonteksGabung $k): void
    {
        $tabel = $k->tabel('organisasi_hubungan_anggota');
        $k->jalankan("DELETE FROM {$tabel} WHERE user_id = ? AND hubungan_id IN (SELECT x.hubungan_id FROM (SELECT hubungan_id FROM {$tabel} WHERE user_id = ?) x)", [$k->b->id, $k->a->id]);
        $k->ganti('organisasi_hubungan_anggota', 'user_id');
    }

    /** Undangan B ikut pindah; yang masih menunggu ditutup bila A sudah anggota atau juga sedang diundang di sana. */
    private function pindahUndangan(KonteksGabung $k): void
    {
        $undangan = $k->tabel('organisasi_undangan');
        $anggota  = $k->tabel('organisasi_anggota');
        foreach ($k->baris("SELECT id, organisasi_id FROM {$undangan} WHERE user_id = ? AND status = ?", [$k->b->id, KelolaUndangan::MENUNGGU]) as $u) {
            $sudah = $k->baris("SELECT 1 AS ada FROM {$anggota} WHERE organisasi_id = ? AND user_id = ? AND aktif = 1", [$u['organisasi_id'], $k->a->id]) !== []
                || $k->baris("SELECT 1 AS ada FROM {$undangan} WHERE organisasi_id = ? AND user_id = ? AND status = ?", [$u['organisasi_id'], $k->a->id, KelolaUndangan::MENUNGGU]) !== [];
            if ($sudah) {
                $k->jalankan("UPDATE {$undangan} SET status = ?, diputuskan_pada = ? WHERE id = ?", [KelolaUndangan::DIBATALKAN, gmdate('Y-m-d H:i:s'), $u['id']]);
            }
        }
        $k->ganti('organisasi_undangan', 'user_id');
    }

    /** @param array<string, mixed> $x */
    private static function adminTetap(array $x): bool
    {
        return $x['peran'] === KelolaOrganisasi::PERAN_ADMIN && ($x['berakhir'] ?? null) === null && ($x['ditangguhkan_pada'] ?? null) === null;
    }

    /** @param list<mixed> $kecuali nomor keanggotaan */
    private function adaAdminLain(KonteksGabung $k, int $org, array $kecuali): bool
    {
        foreach ($k->baris('SELECT * FROM ' . $k->tabel('organisasi_anggota') . ' WHERE organisasi_id = ? AND aktif = 1 AND id NOT IN (?, ?)', [$org, ...$kecuali]) as $x) {
            if (self::adminTetap($x)) {
                return true;
            }
        }

        return false;
    }

    private static function terdekat(mixed $x, mixed $y): ?string
    {
        $ada = array_filter([$x, $y], static fn (mixed $t): bool => $t !== null);

        return $ada === [] ? null : (string) min($ada);
    }

    private function catat(KonteksGabung $k, int $org, string $keterangan): void
    {
        $k->jalankan(
            'INSERT INTO ' . $k->tabel('organisasi_riwayat') . ' (organisasi_id, sasaran_id, peristiwa, keterangan, waktu) VALUES (?, ?, ?, ?, ?)',
            [$org, $k->a->id, KelolaOrganisasi::GABUNG_AKUN, mb_substr($keterangan, 0, 255, 'UTF-8'), gmdate('Y-m-d H:i:s')],
        );
    }
}
