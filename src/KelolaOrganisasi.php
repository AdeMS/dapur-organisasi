<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Database\IdBaru;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\AdapterInterface;
use Throwable;

/**
 * Data organisasi: membuat dan mengubah organisasi, anggota, peran dasar, peran modul, dan riwayatnya.
 *
 * Aturan yang dijaga di sini (bukan di halaman), agar berlaku juga untuk perintah dan modul lain:
 * - setiap organisasi selalu punya paling sedikit satu admin aktif;
 * - peran modul harus terdaftar di DaftarIzin;
 * - setiap perubahan dicatat di riwayat organisasi.
 */
final class KelolaOrganisasi
{
    public const PERAN_ADMIN   = 'admin';
    public const PERAN_ANGGOTA = 'anggota';
    public const PERAN = [self::PERAN_ADMIN, self::PERAN_ANGGOTA];

    public const LABEL_PERAN = [self::PERAN_ADMIN => 'Admin', self::PERAN_ANGGOTA => 'Anggota'];

    public const PANJANG_NAMA_MAKS    = 150;
    public const PANJANG_SINGKAT_MAKS = 30;
    public const PANJANG_INISIAL_MAKS = 10;

    // Peristiwa riwayat.
    public const BUAT          = 'buat';
    public const UBAH          = 'ubah';
    public const AKTIFKAN      = 'aktifkan';
    public const NONAKTIFKAN   = 'nonaktifkan';
    public const TAMBAH        = 'tambah_anggota';
    public const KELUARKAN     = 'keluarkan';
    public const UBAH_PERAN    = 'ubah_peran';
    public const PERAN_MODUL   = 'peran_modul';

    public const LABEL_PERISTIWA = [
        self::BUAT        => 'Organisasi dibuat',
        self::UBAH        => 'Data diubah',
        self::AKTIFKAN    => 'Diaktifkan',
        self::NONAKTIFKAN => 'Dinonaktifkan',
        self::TAMBAH      => 'Anggota ditambahkan',
        self::KELUARKAN   => 'Anggota dikeluarkan',
        self::UBAH_PERAN  => 'Peran diubah',
        self::PERAN_MODUL => 'Peran modul diubah',
    ];

    public const PESAN_BELUM_DIPASANG = 'Tabel organisasi belum dibuat. Jalankan "php dapur pasang" dari folder inti Dapur.';

    private const HURUF_KODE = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private ?bool $tersedia = null;

    public function __construct(
        private readonly AdapterInterface $db,
        private readonly NamaTabel $t,
        private readonly DaftarIzin $izin = new DaftarIzin(),
    ) {
    }

    public function daftarIzin(): DaftarIzin
    {
        return $this->izin;
    }

    public function tersedia(): bool
    {
        if ($this->tersedia === null) {
            try {
                $this->baris('SELECT 1 FROM ' . $this->q($this->t->riwayat) . ' WHERE 1 = 0');
                $this->baris('SELECT 1 FROM ' . $this->q($this->t->peran) . ' WHERE 1 = 0');
                $this->baris('SELECT inisial FROM ' . $this->q($this->t->organisasi) . ' WHERE 1 = 0');
                $this->tersedia = true;
            } catch (Throwable) {
                $this->tersedia = false;
            }
        }

        return $this->tersedia;
    }

    public static function kode(): string
    {
        $hasil = '';
        for ($i = 0; $i < 22; $i++) {
            $hasil .= self::HURUF_KODE[random_int(0, 61)];
        }

        return $hasil;
    }

    public static function kodeSah(string $kode): bool
    {
        return preg_match('/^[0-9A-Za-z]{22}$/', $kode) === 1;
    }

    // ---------------------------------------------------------------- organisasi

    /**
     * Membuat organisasi di satu lingkup, dengan admin pertamanya.
     *
     * @throws GagalOrganisasi
     */
    public function buat(string $lingkup, string $nama, string $namaSingkat, string $inisial, int $adminId, ?int $pelakuId, string $ip = ''): Organisasi
    {
        [$nama, $namaSingkat, $inisial] = self::periksaNama($nama, $namaSingkat, $inisial);
        if ($this->organisasiBernama($lingkup, $nama) !== null) {
            throw new GagalOrganisasi("Organisasi bernama {$nama} sudah ada.");
        }
        if ($inisial !== '' && $this->organisasiBerinisial($lingkup, $inisial) !== null) {
            throw new GagalOrganisasi("Inisial {$inisial} sudah dipakai organisasi lain.");
        }

        $kode = self::kode();
        $id   = $this->transaksiDb(function () use ($lingkup, $nama, $namaSingkat, $inisial, $adminId, $pelakuId, $ip, $kode): int {
            $this->jalankan(
                'INSERT INTO ' . $this->q($this->t->organisasi) . ' (kode, lingkup, nama, nama_singkat, inisial, aktif, dibuat_oleh, dibuat_pada) VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
                [$kode, $lingkup, $nama, $namaSingkat === '' ? null : $namaSingkat, $inisial === '' ? null : $inisial, $pelakuId, self::sekarang()],
            );
            $id = IdBaru::dari($this->db);
            $this->catat($id, self::BUAT, $pelakuId, null, $nama, $ip);
            $this->sisipAnggota($id, $adminId, self::PERAN_ADMIN);
            $this->catat($id, self::TAMBAH, $pelakuId, $adminId, 'peran admin', $ip);

            return $id;
        });

        return $this->cariId($id) ?? throw new GagalOrganisasi('Organisasi gagal dibuat.');
    }

    /** @throws GagalOrganisasi */
    public function ubah(Organisasi $o, string $nama, string $namaSingkat, string $inisial, ?int $pelakuId, string $ip = ''): void
    {
        [$nama, $namaSingkat, $inisial] = self::periksaNama($nama, $namaSingkat, $inisial);
        $lain = $this->organisasiBernama($o->lingkup, $nama);
        if ($lain !== null && $lain->id !== $o->id) {
            throw new GagalOrganisasi("Organisasi bernama {$nama} sudah ada.");
        }
        $lain = $inisial === '' ? null : $this->organisasiBerinisial($o->lingkup, $inisial);
        if ($lain !== null && $lain->id !== $o->id) {
            throw new GagalOrganisasi("Inisial {$inisial} sudah dipakai organisasi lain.");
        }
        if ($nama === $o->nama && $namaSingkat === (string) $o->namaSingkat && $inisial === (string) $o->inisial) {
            return;
        }

        $this->jalankan(
            'UPDATE ' . $this->q($this->t->organisasi) . ' SET nama = ?, nama_singkat = ?, inisial = ? WHERE id = ?',
            [$nama, $namaSingkat === '' ? null : $namaSingkat, $inisial === '' ? null : $inisial, $o->id],
        );
        $pendek = implode(' · ', array_filter([$namaSingkat, $inisial], static fn (string $s): bool => $s !== ''));
        $this->catat($o->id, self::UBAH, $pelakuId, null, $nama . ($pendek !== '' ? " ({$pendek})" : ''), $ip);
    }

    public function aturAktif(Organisasi $o, bool $aktif, ?int $pelakuId, string $ip = ''): void
    {
        if ($o->aktif === $aktif) {
            return;
        }
        $this->jalankan('UPDATE ' . $this->q($this->t->organisasi) . ' SET aktif = ? WHERE id = ?', [$aktif ? 1 : 0, $o->id]);
        $this->catat($o->id, $aktif ? self::AKTIFKAN : self::NONAKTIFKAN, $pelakuId, null, '', $ip);
    }

    public function cariId(int $id): ?Organisasi
    {
        $b = $this->baris('SELECT * FROM ' . $this->q($this->t->organisasi) . ' WHERE id = ?', [$id]);

        return $b === [] ? null : Organisasi::dariBaris($b[0]);
    }

    /** Organisasi dengan kode ini di lingkup ini (organisasi lingkup lain tidak pernah ditemukan). */
    public function cariKode(string $lingkup, string $kode): ?Organisasi
    {
        if (! self::kodeSah($kode)) {
            return null;
        }
        $b = $this->baris('SELECT * FROM ' . $this->q($this->t->organisasi) . ' WHERE kode = ? AND lingkup = ?', [$kode, $lingkup]);

        return $b === [] ? null : Organisasi::dariBaris($b[0]);
    }

    /**
     * Semua organisasi di satu lingkup, dengan jumlah anggota aktif.
     *
     * @return list<array{organisasi: Organisasi, anggota: int}>
     */
    public function semua(string $lingkup): array
    {
        $o = $this->q($this->t->organisasi);
        $a = $this->q($this->t->anggota);

        return array_map(static fn (array $b): array => ['organisasi' => Organisasi::dariBaris($b), 'anggota' => (int) $b['jumlah_anggota']], $this->baris(
            "SELECT o.*, (SELECT COUNT(*) FROM {$a} a WHERE a.organisasi_id = o.id AND a.aktif = 1) AS jumlah_anggota"
            . " FROM {$o} o WHERE o.lingkup = ? ORDER BY LOWER(o.nama)",
            [$lingkup],
        ));
    }

    /**
     * Organisasi aktif tempat user menjadi anggota aktif di lingkup ini, urut nama.
     *
     * @return list<array{organisasi: Organisasi, peran: string}>
     */
    public function untukUser(int $userId, string $lingkup): array
    {
        $o = $this->q($this->t->organisasi);
        $a = $this->q($this->t->anggota);

        return array_map(static fn (array $b): array => ['organisasi' => Organisasi::dariBaris($b), 'peran' => (string) $b['peran_anggota']], $this->baris(
            "SELECT o.*, a.peran AS peran_anggota FROM {$o} o JOIN {$a} a ON a.organisasi_id = o.id"
            . ' WHERE a.user_id = ? AND a.aktif = 1 AND o.aktif = 1 AND o.lingkup = ? ORDER BY LOWER(o.nama)',
            [$userId, $lingkup],
        ));
    }

    // ---------------------------------------------------------------- anggota

    /**
     * Keanggotaan satu user di satu organisasi (aktif maupun tidak), beserta peran modulnya.
     *
     * @return array{id: int, peran: string, aktif: bool, peran_modul: list<string>}|null
     */
    public function keanggotaan(int $organisasiId, int $userId): ?array
    {
        $b = $this->baris('SELECT id, peran, aktif FROM ' . $this->q($this->t->anggota) . ' WHERE organisasi_id = ? AND user_id = ?', [$organisasiId, $userId]);
        if ($b === []) {
            return null;
        }

        return [
            'id'          => (int) $b[0]['id'],
            'peran'       => (string) $b[0]['peran'],
            'aktif'       => (int) $b[0]['aktif'] === 1,
            'peran_modul' => $this->peranModul((int) $b[0]['id']),
        ];
    }

    /**
     * Anggota aktif satu organisasi, admin dulu lalu urut nama.
     *
     * @return list<array{user_id: int, kode: ?string, nama: string, email: string, peran: string, peran_modul: list<string>, sejak: string, akun_aktif: bool}>
     */
    public function anggota(int $organisasiId): array
    {
        $a = $this->q($this->t->anggota);
        $u = $this->q($this->t->user);
        $baris = $this->baris(
            "SELECT a.id, a.user_id, a.peran, a.dibuat_pada, u.kode, u.nama, u.email, u.aktif AS akun_aktif FROM {$a} a JOIN {$u} u ON u.id = a.user_id"
            . " WHERE a.organisasi_id = ? AND a.aktif = 1 ORDER BY CASE WHEN a.peran = 'admin' THEN 0 ELSE 1 END, LOWER(u.nama)",
            [$organisasiId],
        );

        // Peran modul semua anggota diambil sekaligus.
        $peran = [];
        if ($baris !== []) {
            $id = array_map(static fn (array $b): int => (int) $b['id'], $baris);
            foreach ($this->baris(
                'SELECT anggota_id, peran FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id IN (' . implode(', ', array_fill(0, count($id), '?')) . ') ORDER BY peran',
                $id,
            ) as $p) {
                $peran[(int) $p['anggota_id']][] = (string) $p['peran'];
            }
        }

        return array_map(static fn (array $b): array => [
            'user_id'     => (int) $b['user_id'],
            'kode'        => isset($b['kode']) && $b['kode'] !== '' ? (string) $b['kode'] : null,
            'nama'        => (string) $b['nama'],
            'email'       => (string) $b['email'],
            'peran'       => (string) $b['peran'],
            'peran_modul' => $peran[(int) $b['id']] ?? [],
            'sejak'       => (string) $b['dibuat_pada'],
            'akun_aktif'  => (int) $b['akun_aktif'] === 1,
        ], $baris);
    }

    /** @throws GagalOrganisasi */
    public function tambahAnggota(Organisasi $o, int $userId, string $peran, ?int $pelakuId, string $ip = ''): void
    {
        self::periksaPeran($peran);
        $ada = $this->keanggotaan($o->id, $userId);
        if ($ada !== null && $ada['aktif']) {
            throw new GagalOrganisasi('User ini sudah menjadi anggota.');
        }

        if ($ada !== null) {
            // Pernah menjadi anggota: diaktifkan lagi tanpa peran modul lama.
            $this->transaksiDb(function () use ($ada, $peran): void {
                $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET aktif = 1, peran = ?, dibuat_pada = ? WHERE id = ?', [$peran, self::sekarang(), $ada['id']]);
                $this->jalankan('DELETE FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id = ?', [$ada['id']]);
            });
        } else {
            $this->sisipAnggota($o->id, $userId, $peran);
        }
        $this->catat($o->id, self::TAMBAH, $pelakuId, $userId, "peran {$peran}", $ip);
    }

    /** @throws GagalOrganisasi */
    public function ubahPeran(Organisasi $o, int $userId, string $peran, ?int $pelakuId, string $ip = ''): void
    {
        self::periksaPeran($peran);
        $ada = $this->anggotaAktif($o, $userId);
        if ($ada['peran'] === $peran) {
            return;
        }
        if ($ada['peran'] === self::PERAN_ADMIN && $this->jumlahAdmin($o->id) <= 1) {
            throw new GagalOrganisasi('Organisasi harus punya paling sedikit satu admin. Jadikan anggota lain admin lebih dulu.');
        }

        $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET peran = ? WHERE id = ?', [$peran, $ada['id']]);
        $this->catat($o->id, self::UBAH_PERAN, $pelakuId, $userId, "{$ada['peran']} -> {$peran}", $ip);
    }

    /**
     * Mengganti seluruh peran modul seorang anggota.
     *
     * @param list<string> $peran
     * @throws GagalOrganisasi
     */
    public function aturPeranModul(Organisasi $o, int $userId, array $peran, ?int $pelakuId, string $ip = ''): void
    {
        $ada   = $this->anggotaAktif($o, $userId);
        $peran = array_values(array_unique($peran));
        sort($peran);
        foreach ($peran as $p) {
            if (! $this->izin->adaPeran($p)) {
                throw new GagalOrganisasi("Peran {$p} tidak dikenal.");
            }
        }
        if ($peran === $ada['peran_modul']) {
            return;
        }

        $this->transaksiDb(function () use ($ada, $peran): void {
            $this->jalankan('DELETE FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id = ?', [$ada['id']]);
            foreach ($peran as $p) {
                $this->jalankan('INSERT INTO ' . $this->q($this->t->peran) . ' (anggota_id, peran) VALUES (?, ?)', [$ada['id'], $p]);
            }
        });
        $this->catat($o->id, self::PERAN_MODUL, $pelakuId, $userId, $peran === [] ? '(tanpa peran modul)' : implode(', ', $peran), $ip);
    }

    /**
     * Mengeluarkan anggota. Barisnya disimpan (nonaktif) agar riwayat tetap utuh; peran modulnya dihapus.
     *
     * @throws GagalOrganisasi
     */
    public function keluarkan(Organisasi $o, int $userId, ?int $pelakuId, string $ip = ''): void
    {
        $ada = $this->anggotaAktif($o, $userId);
        if ($ada['peran'] === self::PERAN_ADMIN && $this->jumlahAdmin($o->id) <= 1) {
            throw new GagalOrganisasi('Admin terakhir tidak bisa dikeluarkan. Jadikan anggota lain admin lebih dulu.');
        }

        $this->transaksiDb(function () use ($ada): void {
            $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET aktif = 0 WHERE id = ?', [$ada['id']]);
            $this->jalankan('DELETE FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id = ?', [$ada['id']]);
        });
        $this->catat($o->id, self::KELUARKAN, $pelakuId, $userId, '', $ip);
    }

    public function jumlahAdmin(int $organisasiId): int
    {
        return (int) $this->baris(
            'SELECT COUNT(*) AS n FROM ' . $this->q($this->t->anggota) . ' WHERE organisasi_id = ? AND aktif = 1 AND peran = ?',
            [$organisasiId, self::PERAN_ADMIN],
        )[0]['n'];
    }

    // ---------------------------------------------------------------- riwayat

    /**
     * Riwayat terbaru satu organisasi.
     *
     * @return list<array{peristiwa: string, label: string, keterangan: string, waktu: string, pelaku: ?string, sasaran: ?string}>
     */
    public function riwayat(int $organisasiId, int $jumlah = 50): array
    {
        $r = $this->q($this->t->riwayat);
        $u = $this->q($this->t->user);

        return array_map(static fn (array $b): array => [
            'peristiwa'  => (string) $b['peristiwa'],
            'label'      => self::LABEL_PERISTIWA[$b['peristiwa']] ?? (string) $b['peristiwa'],
            'keterangan' => (string) ($b['keterangan'] ?? ''),
            'waktu'      => (string) $b['waktu'],
            'pelaku'     => isset($b['pelaku']) ? (string) $b['pelaku'] : null,
            'sasaran'    => isset($b['sasaran']) ? (string) $b['sasaran'] : null,
        ], $this->baris(
            "SELECT r.peristiwa, r.keterangan, r.waktu, p.nama AS pelaku, s.nama AS sasaran FROM {$r} r"
            . " LEFT JOIN {$u} p ON p.id = r.pelaku_id LEFT JOIN {$u} s ON s.id = r.sasaran_id"
            . ' WHERE r.organisasi_id = ? ORDER BY r.waktu DESC, r.id DESC LIMIT ' . max(1, min(500, $jumlah)),
            [$organisasiId],
        ));
    }

    // ---------------------------------------------------------------- bagian dalam

    /** @return array{id: int, peran: string, aktif: bool, peran_modul: list<string>} */
    private function anggotaAktif(Organisasi $o, int $userId): array
    {
        $ada = $this->keanggotaan($o->id, $userId);
        if ($ada === null || ! $ada['aktif']) {
            throw new GagalOrganisasi('User ini bukan anggota organisasi.');
        }

        return $ada;
    }

    /** @return list<string> */
    private function peranModul(int $anggotaId): array
    {
        return array_map(
            static fn (array $b): string => (string) $b['peran'],
            $this->baris('SELECT peran FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id = ? ORDER BY peran', [$anggotaId]),
        );
    }

    private function sisipAnggota(int $organisasiId, int $userId, string $peran): void
    {
        $this->jalankan(
            'INSERT INTO ' . $this->q($this->t->anggota) . ' (organisasi_id, user_id, peran, aktif, dibuat_pada) VALUES (?, ?, ?, 1, ?)',
            [$organisasiId, $userId, $peran, self::sekarang()],
        );
    }

    private function organisasiBernama(string $lingkup, string $nama): ?Organisasi
    {
        $b = $this->baris(
            'SELECT * FROM ' . $this->q($this->t->organisasi) . ' WHERE lingkup = ? AND LOWER(nama) = ?',
            [$lingkup, mb_strtolower($nama, 'UTF-8')],
        );

        return $b === [] ? null : Organisasi::dariBaris($b[0]);
    }

    /** Organisasi lain di lingkup yang sama dengan inisial ini (huruf besar/kecil dianggap sama). */
    private function organisasiBerinisial(string $lingkup, string $inisial): ?Organisasi
    {
        $b = $this->baris(
            'SELECT * FROM ' . $this->q($this->t->organisasi) . ' WHERE lingkup = ? AND LOWER(inisial) = ?',
            [$lingkup, mb_strtolower($inisial, 'UTF-8')],
        );

        return $b === [] ? null : Organisasi::dariBaris($b[0]);
    }

    private function catat(int $organisasiId, string $peristiwa, ?int $pelakuId, ?int $sasaranId, string $keterangan, string $ip): void
    {
        $this->jalankan(
            'INSERT INTO ' . $this->q($this->t->riwayat) . ' (organisasi_id, pelaku_id, sasaran_id, peristiwa, keterangan, ip, waktu) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$organisasiId, $pelakuId, $sasaranId, $peristiwa, mb_substr($keterangan, 0, 255, 'UTF-8'), substr($ip, 0, 45), self::sekarang()],
        );
    }

    /**
     * Inisial (mis. AMT) boleh kosong, tanpa spasi: huruf, angka, titik, tanda hubung, atau &.
     *
     * @return array{0: string, 1: string, 2: string} nama, nama singkat, dan inisial yang sudah dirapikan
     * @throws GagalOrganisasi
     */
    private static function periksaNama(string $nama, string $namaSingkat, string $inisial = ''): array
    {
        $nama        = trim((string) preg_replace('/\s+/u', ' ', $nama));
        $namaSingkat = trim((string) preg_replace('/\s+/u', ' ', $namaSingkat));
        $inisial     = trim($inisial);
        if (mb_strlen($inisial, 'UTF-8') > self::PANJANG_INISIAL_MAKS) {
            throw new GagalOrganisasi(sprintf('Inisial paling panjang %d karakter.', self::PANJANG_INISIAL_MAKS));
        }
        if ($inisial !== '' && preg_match('/^[\p{L}\p{N}.&-]+$/u', $inisial) !== 1) {
            throw new GagalOrganisasi('Inisial hanya boleh berisi huruf, angka, titik, tanda hubung, atau &, tanpa spasi.');
        }
        if ($nama === '' || mb_strlen($nama, 'UTF-8') > self::PANJANG_NAMA_MAKS) {
            throw new GagalOrganisasi(sprintf('Nama organisasi wajib diisi, paling panjang %d karakter.', self::PANJANG_NAMA_MAKS));
        }
        if (mb_strlen($namaSingkat, 'UTF-8') > self::PANJANG_SINGKAT_MAKS) {
            throw new GagalOrganisasi(sprintf('Nama singkat paling panjang %d karakter.', self::PANJANG_SINGKAT_MAKS));
        }
        if (preg_match('/[\x00-\x1f\x7f]/u', $nama . $namaSingkat) !== 0) {
            throw new GagalOrganisasi('Nama tidak boleh berisi karakter kendali.');
        }

        return [$nama, $namaSingkat, $inisial];
    }

    private static function periksaPeran(string $peran): void
    {
        if (! in_array($peran, self::PERAN, true)) {
            throw new GagalOrganisasi('Peran tidak dikenal.');
        }
    }

    private static function sekarang(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function q(string $nama): string
    {
        return $this->db->getPlatform()->quoteIdentifier($nama);
    }

    /** @param list<mixed> $nilai */
    private function jalankan(string $sql, array $nilai = []): void
    {
        $this->db->query($sql, $nilai === [] ? Adapter::QUERY_MODE_EXECUTE : $nilai);
    }

    /**
     * @param list<mixed> $nilai
     * @return list<array<string, mixed>>
     */
    private function baris(string $sql, array $nilai = []): array
    {
        $hasil = [];
        foreach ($this->db->query($sql, $nilai === [] ? Adapter::QUERY_MODE_EXECUTE : $nilai) as $r) {
            $hasil[] = is_array($r) ? $r : (array) $r->getArrayCopy();
        }

        return $hasil;
    }

    private function transaksiDb(callable $kerja): mixed
    {
        $koneksi = $this->db->getDriver()->getConnection();
        $pdo     = $koneksi->getResource();
        if (($pdo instanceof \PDO && $pdo->inTransaction()) || $koneksi->inTransaction()) {
            return $kerja();
        }
        $koneksi->beginTransaction();
        try {
            $hasil = $kerja();
            $koneksi->commit();

            return $hasil;
        } catch (Throwable $e) {
            $koneksi->rollback();
            throw $e;
        }
    }
}
