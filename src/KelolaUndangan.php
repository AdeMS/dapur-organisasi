<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\User\BatasanDomain;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\RiwayatAkun;
use AdeMS\Dapur\User\User;
use Laminas\Db\Adapter\AdapterInterface;

/**
 * Undangan menjadi anggota organisasi. Orang yang diundang BELUM menjadi anggota: ia melihat undangannya (lonceng dan
 * halaman Organisasi) lalu menerima atau menolak. Peran, peran modul, dan masa berlaku yang ditawarkan baru berlaku
 * saat undangan diterima.
 *
 * - Undangan berlaku HARI_BERLAKU hari; sesudah itu kedaluwarsa dengan sendirinya (ditandai saat daftar dibaca).
 * - Admin bisa membatalkan undangan yang menunggu, dan mengirim ulang undangan yang menunggu atau kedaluwarsa.
 * - Satu orang hanya punya satu undangan yang menunggu per organisasi.
 * - Akun yang belum punya akses ke website diberi akses sebagai anggota website saat diundang, supaya bisa masuk dan
 *   menjawab (batasan domain email website tetap berlaku). Akses itu TIDAK dicabut otomatis bila undangan ditolak,
 *   sama seperti anggota yang dikeluarkan; admin website mengaturnya di halaman User.
 *
 * Email undangan dikirim oleh halaman (lihat SuratOrganisasi), bukan oleh kelas ini.
 */
final class KelolaUndangan
{
    use AlatDb;

    public const MENUNGGU    = 'menunggu';
    public const DITERIMA    = 'diterima';
    public const DITOLAK     = 'ditolak';
    public const DIBATALKAN  = 'dibatalkan';
    public const KEDALUWARSA = 'kedaluwarsa';

    public const LABEL_STATUS = [
        self::MENUNGGU    => 'Menunggu jawaban',
        self::DITERIMA    => 'Diterima',
        self::DITOLAK     => 'Ditolak',
        self::DIBATALKAN  => 'Dibatalkan',
        self::KEDALUWARSA => 'Kedaluwarsa',
    ];

    /** Lama undangan menunggu jawaban sebelum kedaluwarsa. */
    public const HARI_BERLAKU = 14;
    /** Undangan kedaluwarsa masih tampil di daftar admin (untuk dikirim ulang) selama ini. */
    public const HARI_TAMPIL_LEWAT = 30;

    public function __construct(
        private readonly AdapterInterface $db,
        private readonly NamaTabel $t,
        private readonly KelolaOrganisasi $kelola,
        private readonly DaftarUser $user,
        private readonly ?RiwayatAkun $riwayatAkun = null,
        private readonly BatasanDomain $domain = new BatasanDomain(),
    ) {
    }

    /** Tabel undangan sudah ada ("php dapur pasang" 1.1 sudah dijalankan). */
    public function tersedia(): bool
    {
        return $this->kelola->lengkap();
    }

    // ---------------------------------------------------------------- oleh admin

    /**
     * Mengundang satu akun menjadi anggota.
     *
     * @param string       $email      alamat yang diundang (email akun itu yang dipakai di website ini)
     * @param list<string> $peranModul peran modul yang diberikan saat diterima (diabaikan untuk peran admin)
     * @param string|null  $berakhir   hari terakhir keanggotaan berlaku ('Y-m-d'), atau null untuk tanpa batas
     * @param bool         $akunBaru   akunnya baru saja dibuat untuk undangan ini (belum punya kata sandi sendiri)
     * @return array<string, mixed> undangan yang dibuat (lihat satu())
     * @throws GagalOrganisasi
     */
    public function undang(Organisasi $o, User $sasaran, string $email, string $peran, array $peranModul, ?string $berakhir, int $pelakuId, string $ip = '', bool $akunBaru = false): array
    {
        $this->wajibTersedia();
        if (! $o->aktif) {
            throw new GagalOrganisasi('Organisasi ini sedang nonaktif.');
        }
        if (! in_array($peran, KelolaOrganisasi::PERAN, true)) {
            throw new GagalOrganisasi('Peran tidak dikenal.');
        }
        $peranModul = $peran === KelolaOrganisasi::PERAN_ADMIN ? [] : $this->periksaPeranModul($o, $peranModul);
        $berakhir   = $this->kelola->periksaTanggal($berakhir);

        $ada = $this->kelola->keanggotaan($o->id, $sasaran->id);
        if ($ada !== null && $ada['aktif']) {
            throw new GagalOrganisasi(match ($ada['status']) {
                KelolaOrganisasi::STATUS_TANGGUH  => "{$email} sudah terdaftar sebagai anggota dan sedang ditangguhkan. Aktifkan lagi dari daftar anggota.",
                KelolaOrganisasi::STATUS_BERAKHIR => "{$email} sudah terdaftar sebagai anggota, tetapi masa berlakunya sudah lewat. Perpanjang dari daftar anggota.",
                default                           => "{$email} sudah menjadi anggota.",
            });
        }
        $this->rapikan($o->id);
        if ($this->menunggu($o->id, $sasaran->id) !== null) {
            throw new GagalOrganisasi("{$email} sudah diundang dan belum menjawab. Kirim ulang atau batalkan undangannya lebih dulu.");
        }

        $kode = KelolaOrganisasi::kode();
        $this->transaksiDb(function () use ($o, $sasaran, $email, $peran, $peranModul, $berakhir, $pelakuId, $ip, $akunBaru, $kode): void {
            $this->pastikanAkses($o, $sasaran, $email, $pelakuId, $ip);
            $kini = $this->kelola->kini();
            $this->jalankan(
                'INSERT INTO ' . $this->q($this->t->undangan)
                . ' (kode, organisasi_id, user_id, email, peran, peran_modul, berakhir, status, akun_baru, pengundang_id, dibuat_pada, kedaluwarsa_pada)'
                . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $kode, $o->id, $sasaran->id, mb_substr($email, 0, 254, 'UTF-8'), $peran, $peranModul === [] ? null : json_encode($peranModul),
                    $berakhir, self::MENUNGGU, $akunBaru ? 1 : 0, $pelakuId, $kini->format('Y-m-d H:i:s'), self::batas($kini),
                ],
            );
            $this->kelola->catat($o->id, KelolaOrganisasi::UNDANG, $pelakuId, $sasaran->id, KelolaOrganisasi::uraianAnggota($peran, $berakhir, $this->kelola->namaPeran($o->id, $peranModul)), $ip);
        });

        return $this->satu($kode) ?? throw new GagalOrganisasi('Undangan gagal dibuat.');
    }

    /**
     * Mengundang email yang belum punya akun: akunnya dibuat (dengan kata sandi sementara acak yang tidak diberikan ke
     * siapa pun), lalu diundang. Pemilik email membuat kata sandinya sendiri lewat undangan adems/dapur-user, kemudian
     * menjawab undangan organisasinya sesudah masuk. Bila undangan ditolak aturan, akun tidak jadi dibuat.
     *
     * @param list<string> $peranModul
     * @return array{undangan: array<string, mixed>, user: User}
     * @throws GagalOrganisasi
     */
    public function undangAkunBaru(Organisasi $o, string $email, string $nama, string $kataSandi, string $peran, array $peranModul, ?string $berakhir, int $pelakuId, string $ip = ''): array
    {
        $this->wajibTersedia();
        if (! $this->domain->cocok($email)) {
            throw new GagalOrganisasi('Website ini hanya menerima email ' . $this->domain->teks() . '.');
        }

        return $this->transaksiDb(function () use ($o, $email, $nama, $kataSandi, $peran, $peranModul, $berakhir, $pelakuId, $ip): array {
            $id   = $this->user->buat($email, $nama, $kataSandi);
            $user = $this->user->cariId($id) ?? throw new GagalOrganisasi('Akun gagal dibuat.');
            if ($this->riwayatAkun !== null && $this->riwayatAkun->tersedia()) {
                $this->riwayatAkun->catat(RiwayatAkun::BUAT_USER, $pelakuId, $id, $o->lingkup, $nama, $ip);
            }

            return ['undangan' => $this->undang($o, $user, $email, $peran, $peranModul, $berakhir, $pelakuId, $ip, true), 'user' => $user];
        });
    }

    /** Membatalkan undangan yang masih menunggu. @throws GagalOrganisasi */
    public function batalkan(Organisasi $o, string $kode, int $pelakuId, string $ip = ''): void
    {
        $u = $this->milikOrganisasi($o, $kode);
        if ($u['status'] !== self::MENUNGGU) {
            throw new GagalOrganisasi('Undangan ini sudah tidak menunggu jawaban.');
        }
        $this->transaksiDb(function () use ($o, $u, $pelakuId, $ip): void {
            $this->tutup($u['id'], self::DIBATALKAN);
            $this->kelola->catat($o->id, KelolaOrganisasi::BATAL_UNDANGAN, $pelakuId, $u['user_id'], '', $ip);
        });
    }

    /**
     * Mengirim ulang undangan yang menunggu atau sudah kedaluwarsa: masa menunggunya dimulai lagi dari sekarang.
     *
     * @return array<string, mixed> undangan sesudah diperbarui (untuk dikirimi email lagi)
     * @throws GagalOrganisasi
     */
    public function kirimUlang(Organisasi $o, string $kode, int $pelakuId, string $ip = ''): array
    {
        $this->rapikan($o->id);
        $u = $this->milikOrganisasi($o, $kode);
        if (! in_array($u['status'], [self::MENUNGGU, self::KEDALUWARSA], true)) {
            throw new GagalOrganisasi('Undangan ini sudah dijawab atau dibatalkan. Buat undangan baru.');
        }
        if (! $o->aktif) {
            throw new GagalOrganisasi('Organisasi ini sedang nonaktif.');
        }
        if ($u['berakhir'] !== null && $u['berakhir'] < $this->kelola->hariIni()) {
            throw new GagalOrganisasi('Masa berlaku yang ditawarkan undangan ini sudah lewat. Batalkan, lalu undang lagi dengan tanggal baru.');
        }
        $ada = $this->kelola->keanggotaan($o->id, $u['user_id']);
        if ($ada !== null && $ada['aktif']) {
            throw new GagalOrganisasi("{$u['email']} sudah menjadi anggota.");
        }
        $sasaran = $this->user->cariId($u['user_id']) ?? throw new GagalOrganisasi('Akun yang diundang sudah tidak ada.');

        $this->transaksiDb(function () use ($o, $u, $sasaran, $pelakuId, $ip): void {
            $this->pastikanAkses($o, $sasaran, $u['email'], $pelakuId, $ip);
            $this->jalankan(
                'UPDATE ' . $this->q($this->t->undangan) . ' SET status = ?, kedaluwarsa_pada = ?, diputuskan_pada = NULL, pengundang_id = ? WHERE id = ?',
                [self::MENUNGGU, self::batas($this->kelola->kini()), $pelakuId, $u['id']],
            );
            $this->kelola->catat($o->id, KelolaOrganisasi::UNDANG_ULANG, $pelakuId, $u['user_id'], '', $ip);
        });

        return $this->satu($kode) ?? throw new GagalOrganisasi('Undangan tidak ditemukan.');
    }

    /**
     * Undangan satu organisasi yang masih perlu perhatian admin: yang menunggu jawaban, dan yang kedaluwarsa belum
     * lama (bisa dikirim ulang). Terbaru dulu.
     *
     * @return list<array<string, mixed>>
     */
    public function untukOrganisasi(int $organisasiId): array
    {
        if (! $this->tersedia()) {
            return [];
        }
        $this->rapikan($organisasiId);
        $lewat = $this->kelola->kini()->modify('-' . self::HARI_TAMPIL_LEWAT . ' days')->format('Y-m-d H:i:s');

        return $this->daftar(
            'u.organisasi_id = ? AND (u.status = ? OR (u.status = ? AND u.kedaluwarsa_pada >= ?))',
            [$organisasiId, self::MENUNGGU, self::KEDALUWARSA, $lewat],
            'u.dibuat_pada DESC, u.id DESC',
        );
    }

    // ---------------------------------------------------------------- oleh orang yang diundang

    /**
     * Undangan yang menunggu jawaban user ini di satu website (hanya dari organisasi yang aktif), terbaru dulu.
     *
     * @return list<array<string, mixed>>
     */
    public function untukUser(int $userId, string $lingkup): array
    {
        if (! $this->tersedia()) {
            return [];
        }
        $this->rapikan(null, $userId);

        return $this->daftar('u.user_id = ? AND u.status = ? AND o.lingkup = ? AND o.aktif = 1', [$userId, self::MENUNGGU, $lingkup], 'u.dibuat_pada DESC, u.id DESC');
    }

    /**
     * Menerima undangan: user menjadi anggota dengan peran, peran modul, dan masa berlaku yang ditawarkan.
     *
     * @throws GagalOrganisasi
     */
    public function terima(string $kode, int $userId, string $ip = ''): Organisasi
    {
        $this->rapikan(null, $userId);
        $u = $this->milikUser($kode, $userId);
        $o = $this->kelola->cariId($u['organisasi_id']);
        if ($o === null || ! $o->aktif) {
            throw new GagalOrganisasi('Organisasi ini sedang nonaktif. Hubungi admin website ini.');
        }
        if ($u['berakhir'] !== null && $u['berakhir'] < $this->kelola->hariIni()) {
            throw new GagalOrganisasi('Masa berlaku yang ditawarkan undangan ini sudah lewat. Minta Admin Organisasi mengundang lagi.');
        }

        $this->transaksiDb(function () use ($o, $u, $userId, $ip): void {
            $ada = $this->kelola->keanggotaan($o->id, $userId);
            if ($ada === null || ! $ada['aktif']) {
                $this->kelola->daftarkan($o, $userId, $u['peran'], $u['berakhir'], $u['peran_modul']);
            }
            $this->tutup($u['id'], self::DITERIMA);
            $this->kelola->catat($o->id, KelolaOrganisasi::TERIMA, $userId, $userId, KelolaOrganisasi::uraianAnggota($u['peran'], $u['berakhir'], $this->kelola->namaPeran($o->id, $u['peran_modul'])), $ip);
        });

        return $o;
    }

    /** Menolak undangan. @throws GagalOrganisasi */
    public function tolak(string $kode, int $userId, string $ip = ''): Organisasi
    {
        $this->rapikan(null, $userId);
        $u = $this->milikUser($kode, $userId);
        $o = $this->kelola->cariId($u['organisasi_id']) ?? throw new GagalOrganisasi('Organisasi tidak ditemukan.');

        $this->transaksiDb(function () use ($o, $u, $userId, $ip): void {
            $this->tutup($u['id'], self::DITOLAK);
            $this->kelola->catat($o->id, KelolaOrganisasi::TOLAK, $userId, $userId, '', $ip);
        });

        return $o;
    }

    /**
     * Undangan yang dibuat user ini dan dijawab (diterima atau ditolak) dalam $hari hari terakhir, untuk dikabarkan
     * kepadanya. Terbaru dulu.
     *
     * @return list<array<string, mixed>>
     */
    public function hasilUntukPengundang(int $userId, string $lingkup, int $hari = 7): array
    {
        if (! $this->tersedia()) {
            return [];
        }
        $sejak = $this->kelola->kini()->modify('-' . max(1, $hari) . ' days')->format('Y-m-d H:i:s');

        return $this->daftar(
            'u.pengundang_id = ? AND u.user_id <> ? AND u.status IN (?, ?) AND u.diputuskan_pada >= ? AND o.lingkup = ?',
            [$userId, $userId, self::DITERIMA, self::DITOLAK, $sejak, $lingkup],
            'u.diputuskan_pada DESC, u.id DESC',
        );
    }

    /** Apakah akun ini belum pernah masuk (akun baru dari undangan yang belum membuat kata sandinya). */
    public function belumPernahMasuk(int $userId): bool
    {
        $b = $this->baris('SELECT terakhir_masuk FROM ' . $this->q($this->t->user) . ' WHERE id = ?', [$userId]);

        return $b !== [] && ($b[0]['terakhir_masuk'] ?? null) === null;
    }

    // ---------------------------------------------------------------- bagian dalam

    /**
     * Menandai undangan yang masa menunggunya sudah lewat sebagai kedaluwarsa, untuk satu organisasi atau satu user.
     * Murah bila tidak ada yang lewat (satu kueri).
     */
    public function rapikan(?int $organisasiId = null, ?int $userId = null): int
    {
        if (! $this->tersedia() || ($organisasiId === null && $userId === null)) {
            return 0;
        }
        $kolom = $organisasiId !== null ? 'organisasi_id' : 'user_id';
        $lewat = $this->baris(
            'SELECT id, organisasi_id, user_id FROM ' . $this->q($this->t->undangan) . " WHERE {$kolom} = ? AND status = ? AND kedaluwarsa_pada < ?",
            [$organisasiId ?? $userId, self::MENUNGGU, $this->kelola->kini()->format('Y-m-d H:i:s')],
        );
        foreach ($lewat as $b) {
            $this->transaksiDb(function () use ($b): void {
                $this->tutup((int) $b['id'], self::KEDALUWARSA);
                $this->kelola->catat((int) $b['organisasi_id'], KelolaOrganisasi::UNDANGAN_LEWAT, null, (int) $b['user_id'], '', '');
            });
        }

        return count($lewat);
    }

    /**
     * Satu undangan menurut kodenya.
     *
     * @return array{id: int, kode: string, status: string, organisasi_id: int, organisasi: Organisasi, user_id: int, user_kode: ?string, nama: string, email: string, peran: string, peran_modul: list<string>, berakhir: ?string, akun_baru: bool, pengundang_id: ?int, pengundang: ?string, dibuat_pada: string, kedaluwarsa_pada: string, diputuskan_pada: ?string}|null
     */
    public function satu(string $kode): ?array
    {
        if (! KelolaOrganisasi::kodeSah($kode) || ! $this->tersedia()) {
            return null;
        }

        return $this->daftar('u.kode = ?', [$kode], 'u.id')[0] ?? null;
    }

    /**
     * @param list<mixed> $nilai
     * @return list<array<string, mixed>>
     */
    private function daftar(string $syarat, array $nilai, string $urut): array
    {
        $t = $this->q($this->t->undangan);
        $o = $this->q($this->t->organisasi);
        $u = $this->q($this->t->user);

        return array_map(static function (array $b): array {
            $peran = json_decode((string) ($b['peran_modul'] ?? ''), true);
            $org   = [];
            foreach ($b as $kunci => $nilai) {
                if (str_starts_with($kunci, 'o_')) {
                    $org[substr($kunci, 2)] = $nilai;
                }
            }

            return [
                'id'               => (int) $b['id'],
                'kode'             => (string) $b['kode'],
                'status'           => (string) $b['status'],
                'organisasi_id'    => (int) $b['organisasi_id'],
                'organisasi'       => Organisasi::dariBaris($org),
                'user_id'          => (int) $b['user_id'],
                'user_kode'        => isset($b['user_kode']) && $b['user_kode'] !== '' ? (string) $b['user_kode'] : null,
                'nama'             => (string) $b['user_nama'],
                'email'            => (string) $b['email'],
                'peran'            => (string) $b['peran'],
                'peran_modul'      => is_array($peran) ? array_values(array_filter($peran, 'is_string')) : [],
                'berakhir'         => self::tanggal($b['berakhir']),
                'akun_baru'        => (int) $b['akun_baru'] === 1,
                'pengundang_id'    => isset($b['pengundang_id']) ? (int) $b['pengundang_id'] : null,
                'pengundang'       => isset($b['pengundang_nama']) ? (string) $b['pengundang_nama'] : null,
                'dibuat_pada'      => (string) $b['dibuat_pada'],
                'kedaluwarsa_pada' => (string) $b['kedaluwarsa_pada'],
                'diputuskan_pada'  => isset($b['diputuskan_pada']) ? (string) $b['diputuskan_pada'] : null,
            ];
        }, $this->baris(
            'SELECT u.id, u.kode, u.status, u.organisasi_id, u.user_id, u.email, u.peran, u.peran_modul, u.berakhir, u.akun_baru, u.pengundang_id,'
            . ' u.dibuat_pada, u.kedaluwarsa_pada, u.diputuskan_pada, s.kode AS user_kode, s.nama AS user_nama, p.nama AS pengundang_nama,'
            . ' o.id AS o_id, o.kode AS o_kode, o.lingkup AS o_lingkup, o.nama AS o_nama, o.nama_singkat AS o_nama_singkat, o.inisial AS o_inisial,'
            . ' o.aktif AS o_aktif, o.dibuat_pada AS o_dibuat_pada'
            . " FROM {$t} u JOIN {$o} o ON o.id = u.organisasi_id JOIN {$u} s ON s.id = u.user_id LEFT JOIN {$u} p ON p.id = u.pengundang_id"
            . " WHERE {$syarat} ORDER BY {$urut}",
            $nilai,
        ));
    }

    /** Undangan yang masih menunggu untuk satu orang di satu organisasi. */
    private function menunggu(int $organisasiId, int $userId): ?int
    {
        $b = $this->baris(
            'SELECT id FROM ' . $this->q($this->t->undangan) . ' WHERE organisasi_id = ? AND user_id = ? AND status = ?',
            [$organisasiId, $userId, self::MENUNGGU],
        );

        return $b === [] ? null : (int) $b[0]['id'];
    }

    /** @return array<string, mixed> */
    private function milikOrganisasi(Organisasi $o, string $kode): array
    {
        $this->wajibTersedia();
        $u = $this->satu($kode);
        if ($u === null || $u['organisasi_id'] !== $o->id) {
            throw new GagalOrganisasi('Undangan tidak ditemukan.');
        }

        return $u;
    }

    /** Undangan yang masih menunggu jawaban user ini. @return array<string, mixed> */
    private function milikUser(string $kode, int $userId): array
    {
        $this->wajibTersedia();
        $u = $this->satu($kode);
        if ($u === null || $u['user_id'] !== $userId || $u['status'] !== self::MENUNGGU) {
            throw new GagalOrganisasi('Undangan tidak ditemukan atau sudah tidak berlaku.');
        }

        return $u;
    }

    private function tutup(int $id, string $status): void
    {
        $this->jalankan(
            'UPDATE ' . $this->q($this->t->undangan) . ' SET status = ?, diputuskan_pada = ? WHERE id = ?',
            [$status, $this->kelola->kini()->format('Y-m-d H:i:s'), $id],
        );
    }

    /** Akun yang belum punya akses ke website organisasi diberi akses sebagai anggota website. */
    private function pastikanAkses(Organisasi $o, User $sasaran, string $email, int $pelakuId, string $ip): void
    {
        if ($this->user->peran($sasaran->id, $o->lingkup) !== null) {
            return;
        }
        if (! $this->domain->cocok($email)) {
            throw new GagalOrganisasi('Website ini hanya menerima email ' . $this->domain->teks() . '.');
        }
        $this->user->tambahAkses($sasaran->id, $o->lingkup, DaftarUser::PERAN_ANGGOTA, $email);
        if ($this->riwayatAkun !== null && $this->riwayatAkun->tersedia()) {
            $this->riwayatAkun->catat(RiwayatAkun::BERI_AKSES, $pelakuId, $sasaran->id, $o->lingkup, 'peran anggota (undangan organisasi ' . $o->nama . ')', $ip);
        }
    }

    /**
     * @param array<mixed> $peran
     * @return list<string>
     */
    private function periksaPeranModul(Organisasi $o, array $peran): array
    {
        $hasil = [];
        foreach ($peran as $p) {
            if (! is_string($p) || ! $this->kelola->daftarIzinUntuk($o->id, [$p])->adaPeran($p)) {
                throw new GagalOrganisasi('Peran ' . (is_string($p) ? $p : '?') . ' tidak dikenal.');
            }
            $hasil[$p] = true;
        }
        $hasil = array_keys($hasil);
        sort($hasil);

        return $hasil;
    }

    private static function batas(\DateTimeImmutable $kini): string
    {
        return $kini->modify('+' . self::HARI_BERLAKU . ' days')->format('Y-m-d H:i:s');
    }

    private function wajibTersedia(): void
    {
        if (! $this->tersedia()) {
            throw new GagalOrganisasi(KelolaOrganisasi::PESAN_PERLU_PASANG);
        }
    }
}
