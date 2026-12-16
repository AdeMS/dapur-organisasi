<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Database\IdBaru;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Laminas\Db\Adapter\AdapterInterface;
use Laminas\Db\Metadata\Source\Factory;
use Throwable;

/**
 * Data organisasi: membuat dan mengubah organisasi, anggota, peran dasar, peran modul, dan riwayatnya.
 *
 * Aturan yang dijaga di sini (bukan di halaman), agar berlaku juga untuk perintah dan modul lain:
 * - setiap organisasi selalu punya paling sedikit satu admin tetap: aktif, tidak ditangguhkan, dan tanpa tanggal
 *   berakhir;
 * - peran modul harus terdaftar di DaftarIzin;
 * - setiap perubahan dicatat di riwayat organisasi.
 *
 * Keanggotaan BERLAKU bila anggota belum dikeluarkan, tidak sedang ditangguhkan, dan tanggal berakhirnya (bila ada)
 * belum lewat. Tanggal berakhir adalah hari terakhir berlaku, dihitung menurut zona waktu website. Hak anggota yang
 * tidak berlaku berhenti dengan sendirinya; perannya tetap tersimpan sampai ia dikeluarkan.
 */
final class KelolaOrganisasi
{
    use AlatDb;

    /** Pengelola organisasi; di layar disebut "Admin Organisasi" agar tidak tertukar dengan Admin Website. */
    public const PERAN_ADMIN   = 'admin';
    public const PERAN_ANGGOTA = 'anggota';
    public const PERAN = [self::PERAN_ADMIN, self::PERAN_ANGGOTA];

    public const LABEL_PERAN = [self::PERAN_ADMIN => 'Admin Organisasi', self::PERAN_ANGGOTA => 'Anggota'];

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
    public const MASA_BERLAKU  = 'masa_berlaku';
    public const TANGGUHKAN    = 'tangguhkan';
    public const LANJUTKAN     = 'lanjutkan';
    public const UNDANG        = 'undang';
    public const UNDANG_ULANG  = 'undang_ulang';
    public const TERIMA        = 'terima_undangan';
    public const TOLAK         = 'tolak_undangan';
    public const BATAL_UNDANGAN = 'batal_undangan';
    public const UNDANGAN_LEWAT = 'undangan_lewat';
    public const GABUNG_AKUN   = 'gabung_akun';
    public const PERAN_BUAT    = 'peran_buat';
    public const PERAN_UBAH    = 'peran_ubah';
    public const PERAN_HAPUS   = 'peran_hapus';
    public const KELUAR_SENDIRI = 'keluar_sendiri';
    public const MASUK_SENDIRI = 'masuk_sendiri';
    public const LOGO          = 'logo';
    public const HUB_BERI      = 'hub_beri';
    public const HUB_UBAH      = 'hub_ubah';
    public const HUB_ULANG     = 'hub_ulang';
    public const HUB_TERIMA    = 'hub_terima';
    public const HUB_TOLAK     = 'hub_tolak';
    public const HUB_TANGGUH   = 'hub_tangguh';
    public const HUB_LANJUT    = 'hub_lanjut';
    public const HUB_CABUT     = 'hub_cabut';
    public const HUB_LEWAT     = 'hub_lewat';
    public const HUB_ORANG     = 'hub_orang';
    /** Akses ke organisasi lain yang diatur Admin Website, bukan oleh organisasi itu sendiri. */
    public const HUB_WEBSITE   = 'hub_website';

    public const LABEL_PERISTIWA = [
        self::BUAT        => 'Organisasi dibuat',
        self::UBAH        => 'Data diubah',
        self::AKTIFKAN    => 'Diaktifkan',
        self::NONAKTIFKAN => 'Dinonaktifkan',
        self::TAMBAH      => 'Anggota ditambahkan',
        self::KELUARKAN   => 'Anggota dikeluarkan',
        self::UBAH_PERAN  => 'Peran diubah',
        self::PERAN_MODUL => 'Peran modul diubah',
        self::MASA_BERLAKU => 'Masa berlaku diubah',
        self::TANGGUHKAN  => 'Anggota ditangguhkan',
        self::LANJUTKAN   => 'Anggota diaktifkan lagi',
        self::UNDANG      => 'Undangan dikirim',
        self::UNDANG_ULANG => 'Undangan dikirim ulang',
        self::TERIMA      => 'Undangan diterima',
        self::TOLAK       => 'Undangan ditolak',
        self::BATAL_UNDANGAN => 'Undangan dibatalkan',
        self::UNDANGAN_LEWAT => 'Undangan kedaluwarsa',
        self::GABUNG_AKUN => 'Akun digabungkan',
        self::PERAN_BUAT  => 'Peran buatan dibuat',
        self::PERAN_UBAH  => 'Peran buatan diubah',
        self::PERAN_HAPUS => 'Peran buatan dihapus',
        self::KELUAR_SENDIRI => 'Keluar sendiri',
        self::MASUK_SENDIRI => 'Admin Website bergabung',
        self::LOGO        => 'Logo diubah',
        self::HUB_BERI    => 'Akses ditawarkan',
        self::HUB_UBAH    => 'Akses diubah',
        self::HUB_ULANG   => 'Tawaran akses dikirim ulang',
        self::HUB_TERIMA  => 'Akses diterima',
        self::HUB_TOLAK   => 'Akses ditolak',
        self::HUB_TANGGUH => 'Akses ditangguhkan',
        self::HUB_LANJUT  => 'Akses dilanjutkan',
        self::HUB_CABUT   => 'Akses dicabut',
        self::HUB_LEWAT   => 'Tawaran akses kedaluwarsa',
        self::HUB_ORANG   => 'Pemakai akses diubah',
        self::HUB_WEBSITE => 'Akses diatur Admin Website',
    ];

    // Keadaan keanggotaan.
    public const STATUS_AKTIF    = 'aktif';
    public const STATUS_TANGGUH  = 'ditangguhkan';
    public const STATUS_BERAKHIR = 'berakhir';
    public const STATUS_KELUAR   = 'keluar';

    public const LABEL_STATUS = [
        self::STATUS_AKTIF    => 'Aktif',
        self::STATUS_TANGGUH  => 'Ditangguhkan',
        self::STATUS_BERAKHIR => 'Berakhir',
        self::STATUS_KELUAR   => 'Dikeluarkan',
    ];

    public const PANJANG_ALASAN_MAKS = 100;

    public const PESAN_BELUM_DIPASANG = 'Tabel organisasi belum dibuat. Jalankan "php dapur pasang" dari folder inti Dapur.';
    public const PESAN_LOGO_PASANG    = 'Logo butuh pembaruan tabel. Jalankan "php dapur pasang" dari folder inti Dapur.';
    public const PESAN_PERLU_PASANG   = 'Undangan, masa berlaku, dan penangguhan butuh pembaruan tabel. Jalankan "php dapur pasang" dari folder inti Dapur.';

    private const HURUF_KODE = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

    private ?bool $tersedia = null;
    private ?bool $lengkap  = null;
    private ?bool $peranBuatanTersedia = null;
    private ?bool $logoTersedia = null;
    private ?bool $hubunganTersedia = null;
    /** @var array<int, DaftarIzin> daftar izin dengan peran buatan, per organisasi */
    private array $izinOrganisasi = [];
    private readonly DateTimeZone $zona;

    /**
     * @param DateTimeZone|null $zona zona waktu website: menentukan kapan sebuah tanggal berakhir sudah lewat
     * @param Closure|null      $jam  jam sekarang (DateTimeImmutable), untuk uji; bawaan jam server
     */
    public function __construct(
        private readonly AdapterInterface $db,
        private readonly NamaTabel $t,
        private readonly DaftarIzin $izin = new DaftarIzin(),
        ?DateTimeZone $zona = null,
        private readonly ?Closure $jam = null,
    ) {
        $this->zona = $zona ?? new DateTimeZone('UTC');
    }

    /** Izin dan peran bawaan modul; dengan nomor organisasi, ditambah peran buatan organisasi itu. */
    public function daftarIzin(?int $organisasiId = null): DaftarIzin
    {
        if ($organisasiId === null || ! $this->peranBuatanTersedia()) {
            return $this->izin;
        }

        return $this->izinOrganisasi[$organisasiId] ??= $this->izin->denganBuatan($this->peranBuatan($organisasiId));
    }

    /**
     * Seperti daftarIzin(), tetapi peran buatan hanya dibaca bila salah satu $peran memang buatan. Dipakai saat
     * menghitung hak di setiap halaman, agar anggota dengan peran bawaan tidak menambah kueri.
     *
     * @param list<string> $peran
     */
    public function daftarIzinUntuk(int $organisasiId, array $peran): DaftarIzin
    {
        foreach ($peran as $p) {
            if (str_starts_with($p, DaftarIzin::BUATAN)) {
                return $this->daftarIzin($organisasiId);
            }
        }

        return $this->izin;
    }

    /** Dipanggil sesudah peran buatan berubah. */
    public function lupakanPeranBuatan(int $organisasiId): void
    {
        unset($this->izinOrganisasi[$organisasiId]);
    }

    /** Apakah tabel peran buatan (1.3) sudah dipasang. Dibaca dari katalog, aman di tengah transaksi. */
    public function peranBuatanTersedia(): bool
    {
        if ($this->peranBuatanTersedia === null) {
            $this->peranBuatanTersedia = $this->adaTabel($this->t->peranIzin);
        }

        return $this->peranBuatanTersedia;
    }

    /** Apakah tabel hubungan antar organisasi (1.5) sudah dipasang. */
    public function hubunganTersedia(): bool
    {
        return $this->hubunganTersedia ??= $this->adaTabel($this->t->hubunganAnggota);
    }

    private function adaTabel(string $tabel): bool
    {
        try {
            return $this->db->getPlatform()->getName() === 'PostgreSQL'
                ? $this->baris('SELECT to_regclass(?) AS ada', [$this->q($tabel)])[0]['ada'] !== null
                : in_array($tabel, Factory::createSourceFromAdapter($this->db)->getTableNames(), true);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, array{nama: string, keterangan: string, izin: list<string>}> kode => peran, urut nama */
    private function peranBuatan(int $organisasiId): array
    {
        $hasil = [];
        foreach ($this->baris(
            'SELECT b.kode, b.nama, b.keterangan, i.izin FROM ' . $this->q($this->t->peranBuatan) . ' b LEFT JOIN ' . $this->q($this->t->peranIzin)
            . ' i ON i.peran_id = b.id WHERE b.organisasi_id = ? ORDER BY LOWER(b.nama), i.izin',
            [$organisasiId],
        ) as $b) {
            $kode = (string) $b['kode'];
            $hasil[$kode] ??= ['nama' => (string) $b['nama'], 'keterangan' => (string) ($b['keterangan'] ?? ''), 'izin' => []];
            if ($b['izin'] !== null) {
                $hasil[$kode]['izin'][] = (string) $b['izin'];
            }
        }

        return $hasil;
    }

    /**
     * Nama peran untuk catatan riwayat: peran buatan ditulis dengan namanya, karena kodenya tidak bermakna.
     *
     * @param list<string> $peran
     * @return list<string>
     */
    public function namaPeran(int $organisasiId, array $peran): array
    {
        $daftar = $this->daftarIzinUntuk($organisasiId, $peran);

        return array_map(static fn (string $p): string => str_starts_with($p, DaftarIzin::BUATAN) ? $daftar->labelPeran($p) : $p, $peran);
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

    /**
     * Apakah tabel sudah memuat kolom 1.1 (masa berlaku, penangguhan) dan tabel undangan. Sebelum "php dapur pasang"
     * dijalankan, organisasi tetap berjalan seperti 1.0: semua anggota aktif dianggap berlaku.
     *
     * Dibaca dari daftar kolom, bukan dengan mencoba kueri, agar aman dipanggil di tengah transaksi modul lain.
     */
    public function lengkap(): bool
    {
        if ($this->lengkap === null) {
            try {
                $kolom         = $this->kolom($this->t->anggota);
                $this->lengkap = in_array('ditangguhkan_pada', $kolom, true) && in_array('berakhir', $kolom, true);
            } catch (Throwable) {
                $this->lengkap = false;
            }
        }

        return $this->lengkap;
    }

    /**
     * Nama kolom satu tabel.
     *
     * Pemeriksaan ini berjalan di setiap halaman, jadi harus murah. Di PostgreSQL daftar kolom dibaca langsung dari
     * katalog (sekitar 5 milidetik pada sambungan baru); lewat information_schema, yang dipakai pembaca metadata
     * laminas-db, butuh 25 sampai 35 milidetik. Tabel yang belum ada menghasilkan daftar kosong, bukan galat.
     *
     * @return list<string>
     */
    private function kolom(string $tabel): array
    {
        if ($this->db->getPlatform()->getName() !== 'PostgreSQL') {
            return Factory::createSourceFromAdapter($this->db)->getColumnNames($tabel);
        }

        return array_map(
            static fn (array $b): string => (string) $b['attname'],
            $this->baris(
                'SELECT attname FROM pg_attribute WHERE attrelid = to_regclass(?) AND attnum > 0 AND NOT attisdropped',
                [$this->q($tabel)],
            ),
        );
    }

    /** Kolom logo (1.4) sudah dipasang. */
    public function logoTersedia(): bool
    {
        if ($this->logoTersedia === null) {
            try {
                $this->logoTersedia = in_array('logo', $this->kolom($this->t->organisasi), true);
            } catch (Throwable) {
                $this->logoTersedia = false;
            }
        }

        return $this->logoTersedia;
    }

    /** Jam sekarang (UTC). */
    public function kini(): DateTimeImmutable
    {
        $kini = $this->jam !== null ? ($this->jam)() : new DateTimeImmutable('now');
        assert($kini instanceof DateTimeImmutable);

        return $kini->setTimezone(new DateTimeZone('UTC'));
    }

    /** Tanggal hari ini menurut zona waktu website, 'Y-m-d'. */
    public function hariIni(): string
    {
        return $this->kini()->setTimezone($this->zona)->format('Y-m-d');
    }

    /** Tanggal sekian hari dari hari ini menurut zona waktu website, 'Y-m-d'. */
    public function hariKe(int $hari): string
    {
        return $this->kini()->setTimezone($this->zona)->modify(sprintf('%+d days', $hari))->format('Y-m-d');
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
        if ($this->bernama($lingkup, $nama) !== null) {
            throw new GagalOrganisasi("Organisasi bernama {$nama} sudah ada.");
        }
        if ($inisial !== '' && $this->berinisial($lingkup, $inisial) !== null) {
            throw new GagalOrganisasi("Inisial {$inisial} sudah dipakai organisasi lain.");
        }

        $kode = self::kode();
        $id   = $this->transaksiDb(function () use ($lingkup, $nama, $namaSingkat, $inisial, $adminId, $pelakuId, $ip, $kode): int {
            $this->jalankan(
                'INSERT INTO ' . $this->q($this->t->organisasi) . ' (kode, lingkup, nama, nama_singkat, inisial, aktif, dibuat_oleh, dibuat_pada) VALUES (?, ?, ?, ?, ?, 1, ?, ?)',
                [$kode, $lingkup, $nama, $namaSingkat === '' ? null : $namaSingkat, $inisial === '' ? null : $inisial, $pelakuId, $this->sekarang()],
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
        $lain = $this->bernama($o->lingkup, $nama);
        if ($lain !== null && $lain->id !== $o->id) {
            throw new GagalOrganisasi("Organisasi bernama {$nama} sudah ada.");
        }
        $lain = $inisial === '' ? null : $this->berinisial($o->lingkup, $inisial);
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

    /**
     * Mengganti logo (null = dihapus). Mengembalikan kode logo lama, supaya filenya bisa dihapus.
     *
     * @throws GagalOrganisasi
     */
    public function aturLogo(Organisasi $o, ?string $kode, ?int $pelakuId, string $ip = ''): ?string
    {
        if (! $this->logoTersedia()) {
            throw new GagalOrganisasi(self::PESAN_LOGO_PASANG);
        }
        if ($o->logo === $kode) {
            return null;
        }
        $this->jalankan('UPDATE ' . $this->q($this->t->organisasi) . ' SET logo = ? WHERE id = ?', [$kode, $o->id]);
        $this->catat($o->id, self::LOGO, $pelakuId, null, $kode === null ? 'dihapus' : ($o->logo === null ? 'dipasang' : 'diganti'), $ip);

        return $o->logo;
    }

    /** Logo ini milik organisasi di lingkup ini. */
    public function logoDipakai(string $lingkup, string $kode): bool
    {
        return $this->logoTersedia() && $this->baris('SELECT 1 AS ada FROM ' . $this->q($this->t->organisasi) . ' WHERE lingkup = ? AND logo = ?', [$lingkup, $kode]) !== [];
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
     * Organisasi aktif tempat keanggotaan user masih berlaku di lingkup ini, urut nama.
     *
     * @return list<array{organisasi: Organisasi, peran: string}>
     */
    public function untukUser(int $userId, string $lingkup): array
    {
        $o = $this->q($this->t->organisasi);
        $a = $this->q($this->t->anggota);
        [$syarat, $nilai] = $this->syaratBerlaku('a');

        return array_map(static fn (array $b): array => ['organisasi' => Organisasi::dariBaris($b), 'peran' => (string) $b['peran_anggota']], $this->baris(
            "SELECT o.*, a.peran AS peran_anggota FROM {$o} o JOIN {$a} a ON a.organisasi_id = o.id"
            . " WHERE a.user_id = ? AND {$syarat} AND o.aktif = 1 AND o.lingkup = ? ORDER BY LOWER(o.nama)",
            [$userId, ...$nilai, $lingkup],
        ));
    }

    /**
     * Organisasi aktif tempat user terdaftar tetapi keanggotaannya sedang tidak berlaku (ditangguhkan atau sudah
     * berakhir), agar ia tahu kenapa organisasinya tidak bisa dipakai.
     *
     * @return list<array{organisasi: Organisasi, status: string, berakhir: ?string}>
     */
    public function tidakBerlaku(int $userId, string $lingkup): array
    {
        if (! $this->lengkap()) {
            return [];
        }
        $o = $this->q($this->t->organisasi);
        $a = $this->q($this->t->anggota);

        return array_map(fn (array $b): array => [
            'organisasi' => Organisasi::dariBaris($b),
            'status'     => $b['tangguh_anggota'] !== null ? self::STATUS_TANGGUH : self::STATUS_BERAKHIR,
            'berakhir'   => self::tanggal($b['berakhir_anggota']),
        ], $this->baris(
            "SELECT o.*, a.berakhir AS berakhir_anggota, a.ditangguhkan_pada AS tangguh_anggota FROM {$o} o JOIN {$a} a ON a.organisasi_id = o.id"
            . ' WHERE a.user_id = ? AND a.aktif = 1 AND o.aktif = 1 AND o.lingkup = ?'
            . ' AND (a.ditangguhkan_pada IS NOT NULL OR (a.berakhir IS NOT NULL AND a.berakhir < ?)) ORDER BY LOWER(o.nama)',
            [$userId, $lingkup, $this->hariIni()],
        ));
    }

    // ---------------------------------------------------------------- anggota

    /**
     * Keanggotaan satu user di satu organisasi (juga yang sudah dikeluarkan), beserta peran modulnya.
     *
     * - aktif: belum dikeluarkan;
     * - berlaku: aktif, tidak ditangguhkan, dan belum berakhir (hanya keanggotaan berlaku yang memberi hak);
     * - peran_modul: peran modul yang sedang berlaku; peran_rinci: semua peran modul yang diberikan, dengan tanggal
     *   berakhirnya.
     *
     * @return array{id: int, peran: string, aktif: bool, berakhir: ?string, ditangguhkan: bool, status: string, berlaku: bool, peran_modul: list<string>, peran_rinci: array<string, array{berakhir: ?string, berlaku: bool}>}|null
     */
    public function keanggotaan(int $organisasiId, int $userId): ?array
    {
        $kolom = $this->lengkap() ? 'id, peran, aktif, berakhir, ditangguhkan_pada' : 'id, peran, aktif';
        $b     = $this->baris("SELECT {$kolom} FROM " . $this->q($this->t->anggota) . ' WHERE organisasi_id = ? AND user_id = ?', [$organisasiId, $userId]);
        if ($b === []) {
            return null;
        }

        $id    = (int) $b[0]['id'];
        $rinci = $this->peranRinci([$id])[$id] ?? [];

        return $this->susun($b[0], $rinci);
    }

    /**
     * Anggota terdaftar satu organisasi (belum dikeluarkan), admin dulu lalu urut nama. Yang ditangguhkan atau sudah
     * berakhir ikut tampil dengan statusnya.
     *
     * @return list<array{user_id: int, kode: ?string, nama: string, email: string, peran: string, berakhir: ?string, ditangguhkan: bool, status: string, berlaku: bool, peran_modul: list<string>, peran_rinci: array<string, array{berakhir: ?string, berlaku: bool}>, sejak: string, akun_aktif: bool}>
     */
    public function anggota(int $organisasiId): array
    {
        $a     = $this->q($this->t->anggota);
        $u     = $this->q($this->t->user);
        $o     = $this->q($this->t->organisasi);
        $ak    = $this->q($this->t->userAkses);
        $e     = $this->q($this->t->userEmail);
        $masa  = $this->lengkap() ? ', a.berakhir, a.ditangguhkan_pada' : '';
        // Email yang tampil adalah email yang dipilih user untuk website ini (bila ada), bukan selalu email utamanya:
        // email pribadi tidak perlu terlihat rekan satu organisasi.
        $baris = $this->baris(
            "SELECT a.id, a.user_id, a.peran, a.aktif, a.dibuat_pada{$masa}, u.kode, u.nama, COALESCE(e.email, u.email) AS email, u.aktif AS akun_aktif,"
            . " ak.user_id AS punya_akses, o.lingkup"
            . " FROM {$a} a JOIN {$u} u ON u.id = a.user_id JOIN {$o} o ON o.id = a.organisasi_id"
            . " LEFT JOIN {$ak} ak ON ak.user_id = u.id AND ak.lingkup = o.lingkup LEFT JOIN {$e} e ON e.id = ak.email_id AND e.user_id = u.id"
            . " WHERE a.organisasi_id = ? AND a.aktif = 1 ORDER BY CASE WHEN a.peran = 'admin' THEN 0 ELSE 1 END, LOWER(u.nama)",
            [$organisasiId],
        );

        // Peran modul semua anggota diambil sekaligus.
        $peran  = $this->peranRinci(array_map(static fn (array $b): int => (int) $b['id'], $baris));
        $khusus = $this->emailTanpaAkses($baris);

        return array_map(function (array $b) use ($peran, $khusus): array {
            $b['email'] = $khusus[(int) $b['user_id']] ?? $b['email'];
            $k = $this->susun($b, $peran[(int) $b['id']] ?? []);
            unset($k['id'], $k['aktif']);

            return [
                'user_id'    => (int) $b['user_id'],
                'kode'       => isset($b['kode']) && $b['kode'] !== '' ? (string) $b['kode'] : null,
                'nama'       => (string) $b['nama'],
                'email'      => (string) $b['email'],
                'sejak'      => (string) $b['dibuat_pada'],
                'akun_aktif' => (int) $b['akun_aktif'] === 1,
            ] + $k;
        }, $baris);
    }

    /**
     * Email pilihan anggota yang tidak punya baris akses ke website ini (admin super): dapur-user menyimpannya di
     * pengaturan akun dengan kunci "user.email.<lingkup>", berisi nomor email milik akun itu.
     *
     * @param list<array<string, mixed>> $baris baris anggota dengan user_id, punya_akses, lingkup
     * @return array<int, string> user_id => email
     */
    private function emailTanpaAkses(array $baris): array
    {
        $tanpa = array_values(array_filter($baris, static fn (array $b): bool => ($b['punya_akses'] ?? null) === null));
        if ($tanpa === []) {
            return [];
        }
        $id   = array_map(static fn (array $b): int => (int) $b['user_id'], $tanpa);
        $isi  = implode(', ', array_fill(0, count($id), '?'));
        $p    = $this->q($this->t->userPengaturan);
        $e    = $this->q($this->t->userEmail);
        try {
            $atur = $this->baris(
                "SELECT user_id, nilai FROM {$p} WHERE kunci = ? AND user_id IN ({$isi})",
                [substr('user.email.' . (string) $tanpa[0]['lingkup'], 0, 190), ...$id],
            );
            $pilih = [];
            foreach ($atur as $b) {
                if ((int) $b['nilai'] > 0) {
                    $pilih[(int) $b['user_id']] = (int) $b['nilai'];
                }
            }
            if ($pilih === []) {
                return [];
            }
            $email = $this->baris(
                "SELECT id, user_id, email FROM {$e} WHERE id IN (" . implode(', ', array_fill(0, count($pilih), '?')) . ')',
                array_values($pilih),
            );
        } catch (Throwable) {
            return []; // dapur-user lama: tabel pengaturan atau email belum ada
        }

        $hasil = [];
        foreach ($email as $b) {
            // Hanya email yang memang milik akun itu.
            if (($pilih[(int) $b['user_id']] ?? 0) === (int) $b['id']) {
                $hasil[(int) $b['user_id']] = (string) $b['email'];
            }
        }

        return $hasil;
    }

    /**
     * Menjadikan user anggota langsung, tanpa undangan (admin pertama, atau admin website yang menambahkan dirinya).
     * Orang lain diundang lewat KelolaUndangan dan baru menjadi anggota setelah menerima.
     *
     * @param list<string> $peranModul
     * @throws GagalOrganisasi
     */
    public function tambahAnggota(Organisasi $o, int $userId, string $peran, ?int $pelakuId, string $ip = '', ?string $berakhir = null, array $peranModul = []): void
    {
        self::periksaPeran($peran);
        $berakhir = $this->periksaTanggal($berakhir);
        $ada      = $this->keanggotaan($o->id, $userId);
        if ($ada !== null && $ada['aktif']) {
            throw new GagalOrganisasi('User ini sudah menjadi anggota.');
        }

        $this->transaksiDb(fn () => $this->daftarkan($o, $userId, $peran, $berakhir, $peranModul));
        $this->catat($o->id, $pelakuId === $userId ? self::MASUK_SENDIRI : self::TAMBAH, $pelakuId, $userId, self::uraianAnggota($peran, $berakhir, $this->namaPeran($o->id, array_values(array_filter($peranModul, 'is_string')))), $ip);
    }

    /**
     * Mencatat user sebagai anggota (baru, atau yang pernah dikeluarkan diaktifkan lagi tanpa peran modul lamanya),
     * TANPA catatan riwayat: pemanggil yang mencatat peristiwanya. Peran modul yang tidak terdaftar dilewati.
     *
     * @param list<string> $peranModul
     */
    public function daftarkan(Organisasi $o, int $userId, string $peran, ?string $berakhir = null, array $peranModul = []): void
    {
        self::periksaPeran($peran);
        $lengkap = $this->lengkap();
        $ada     = $this->keanggotaan($o->id, $userId);

        $this->transaksiDb(function () use ($o, $userId, $peran, $berakhir, $peranModul, $lengkap, $ada): void {
            if ($ada !== null) {
                $this->jalankan(
                    'UPDATE ' . $this->q($this->t->anggota) . ' SET aktif = 1, peran = ?, dibuat_pada = ?' . ($lengkap ? ', berakhir = ?, ditangguhkan_pada = NULL' : '') . ' WHERE id = ?',
                    $lengkap ? [$peran, $this->sekarang(), $berakhir, $ada['id']] : [$peran, $this->sekarang(), $ada['id']],
                );
                $this->jalankan('DELETE FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id = ?', [$ada['id']]);
                $id = $ada['id'];
            } else {
                $this->sisipAnggota($o->id, $userId, $peran, $berakhir);
                $id = IdBaru::dari($this->db);
            }
            foreach (array_values(array_unique($peranModul)) as $p) {
                if (is_string($p) && $this->daftarIzinUntuk($o->id, [$p])->adaPeran($p)) {
                    $this->jalankan('INSERT INTO ' . $this->q($this->t->peran) . ' (anggota_id, peran) VALUES (?, ?)', [$id, $p]);
                }
            }
        });
    }

    /** @throws GagalOrganisasi */
    public function ubahPeran(Organisasi $o, int $userId, string $peran, ?int $pelakuId, string $ip = ''): void
    {
        self::periksaPeran($peran);
        $ada = $this->anggotaTerdaftar($o, $userId);
        if ($ada['peran'] === $peran) {
            return;
        }
        $this->jagaAdmin($o, $ada, 'Organisasi harus punya paling sedikit satu Admin Organisasi. Jadikan anggota lain Admin Organisasi lebih dulu.');

        $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET peran = ? WHERE id = ?', [$peran, $ada['id']]);
        $this->catat($o->id, self::UBAH_PERAN, $pelakuId, $userId, (self::LABEL_PERAN[$ada['peran']] ?? $ada['peran']) . ' -> ' . self::LABEL_PERAN[$peran], $ip);
    }

    /**
     * Mengganti seluruh peran modul seorang anggota. Tiap peran boleh diberi tanggal berakhir (hari terakhir berlaku).
     *
     * @param list<string>           $peran
     * @param array<string, ?string> $berakhir peran => 'Y-m-d' (kosong atau tidak disebut = tanpa batas)
     * @throws GagalOrganisasi
     */
    public function aturPeranModul(Organisasi $o, int $userId, array $peran, ?int $pelakuId, string $ip = '', array $berakhir = []): void
    {
        $ada   = $this->anggotaTerdaftar($o, $userId);
        $peran = array_values(array_unique($peran));
        sort($peran);
        $lama  = array_map(static fn (array $r): ?string => $r['berakhir'], $ada['peran_rinci']);

        $baru = [];
        foreach ($peran as $p) {
            if (! is_string($p) || ! $this->daftarIzinUntuk($o->id, [$p])->adaPeran($p)) {
                throw new GagalOrganisasi('Peran ' . (is_string($p) ? $p : '?') . ' tidak dikenal.');
            }
            // Peran yang sudah berakhir boleh dibiarkan dengan tanggal lamanya.
            $sampai   = $berakhir[$p] ?? null;
            $baru[$p] = $sampai !== null && $sampai === ($lama[$p] ?? null) ? $sampai : $this->periksaTanggal($sampai);
        }
        if (array_filter($baru) !== [] && ! $this->lengkap()) {
            throw new GagalOrganisasi(self::PESAN_PERLU_PASANG);
        }
        ksort($lama);
        ksort($baru);
        if ($baru === $lama) {
            return;
        }

        $lengkap = $this->lengkap();
        $this->transaksiDb(function () use ($ada, $baru, $lengkap): void {
            $this->jalankan('DELETE FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id = ?', [$ada['id']]);
            foreach ($baru as $p => $sampai) {
                $lengkap
                    ? $this->jalankan('INSERT INTO ' . $this->q($this->t->peran) . ' (anggota_id, peran, berakhir) VALUES (?, ?, ?)', [$ada['id'], $p, $sampai])
                    : $this->jalankan('INSERT INTO ' . $this->q($this->t->peran) . ' (anggota_id, peran) VALUES (?, ?)', [$ada['id'], $p]);
            }
        });

        $uraian = [];
        foreach ($baru as $p => $sampai) {
            $uraian[] = $this->namaPeran($o->id, [$p])[0] . ($sampai !== null ? " (sampai {$sampai})" : '');
        }
        $this->catat($o->id, self::PERAN_MODUL, $pelakuId, $userId, $uraian === [] ? '(tanpa peran modul)' : implode(', ', $uraian), $ip);
    }

    /**
     * Mengatur hari terakhir keanggotaan berlaku ('Y-m-d'), atau null untuk tanpa batas. Sesudah hari itu hak anggota
     * berhenti sendiri; ia tetap terdaftar dan bisa diperpanjang.
     *
     * @throws GagalOrganisasi
     */
    public function aturMasaBerlaku(Organisasi $o, int $userId, ?string $berakhir, ?int $pelakuId, string $ip = ''): void
    {
        $this->wajibLengkap();
        $berakhir = $this->periksaTanggal($berakhir);
        $ada      = $this->anggotaTerdaftar($o, $userId);
        if ($ada['berakhir'] === $berakhir) {
            return;
        }
        if ($berakhir !== null) {
            $this->jagaAdmin($o, $ada, 'Admin Organisasi terakhir tidak bisa diberi tanggal berakhir. Jadikan anggota lain Admin Organisasi lebih dulu.');
        }

        $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET berakhir = ? WHERE id = ?', [$berakhir, $ada['id']]);
        $this->catat($o->id, self::MASA_BERLAKU, $pelakuId, $userId, $berakhir === null ? 'tanpa batas' : "sampai {$berakhir}", $ip);
    }

    /**
     * Menangguhkan anggota: haknya berhenti, peran dan peran modulnya tetap tersimpan sampai diaktifkan lagi.
     *
     * @throws GagalOrganisasi
     */
    public function tangguhkan(Organisasi $o, int $userId, string $alasan, ?int $pelakuId, string $ip = ''): void
    {
        $this->wajibLengkap();
        $alasan = trim((string) preg_replace('/\s+/u', ' ', $alasan));
        if (mb_strlen($alasan, 'UTF-8') > self::PANJANG_ALASAN_MAKS) {
            throw new GagalOrganisasi(sprintf('Alasan paling panjang %d karakter.', self::PANJANG_ALASAN_MAKS));
        }
        $ada = $this->anggotaTerdaftar($o, $userId);
        if ($ada['ditangguhkan']) {
            return;
        }
        $this->jagaAdmin($o, $ada, 'Admin Organisasi terakhir tidak bisa ditangguhkan. Jadikan anggota lain Admin Organisasi lebih dulu.');

        $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET ditangguhkan_pada = ? WHERE id = ?', [$this->sekarang(), $ada['id']]);
        $this->catat($o->id, self::TANGGUHKAN, $pelakuId, $userId, $alasan, $ip);
    }

    /** Mengaktifkan lagi anggota yang ditangguhkan. @throws GagalOrganisasi */
    public function lanjutkan(Organisasi $o, int $userId, ?int $pelakuId, string $ip = ''): void
    {
        $this->wajibLengkap();
        $ada = $this->anggotaTerdaftar($o, $userId);
        if (! $ada['ditangguhkan']) {
            return;
        }

        $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET ditangguhkan_pada = NULL WHERE id = ?', [$ada['id']]);
        $this->catat($o->id, self::LANJUTKAN, $pelakuId, $userId, '', $ip);
    }

    /**
     * Mengeluarkan anggota, atau anggota yang keluar sendiri (pelakunya dia sendiri). Barisnya disimpan (nonaktif) agar
     * riwayat tetap utuh; peran modulnya dihapus.
     *
     * @throws GagalOrganisasi
     */
    public function keluarkan(Organisasi $o, int $userId, ?int $pelakuId, string $ip = ''): void
    {
        $sendiri = $pelakuId === $userId;
        $ada = $this->anggotaTerdaftar($o, $userId);
        $this->jagaAdmin($o, $ada, $sendiri
            ? 'Anda Admin Organisasi terakhir, jadi belum bisa keluar. Jadikan anggota lain Admin Organisasi lebih dulu.'
            : 'Admin Organisasi terakhir tidak bisa dikeluarkan. Jadikan anggota lain Admin Organisasi lebih dulu.');

        $lengkap = $this->lengkap();
        $this->transaksiDb(function () use ($o, $userId, $ada, $lengkap): void {
            $this->jalankan('UPDATE ' . $this->q($this->t->anggota) . ' SET aktif = 0' . ($lengkap ? ', berakhir = NULL, ditangguhkan_pada = NULL' : '') . ' WHERE id = ?', [$ada['id']]);
            $this->jalankan('DELETE FROM ' . $this->q($this->t->peran) . ' WHERE anggota_id = ?', [$ada['id']]);
            if ($this->hubunganTersedia()) {
                // Pilihannya sebagai pemakai akses dari organisasi lain ikut hilang, agar tidak hidup lagi bila ia kelak kembali.
                $this->jalankan(
                    'DELETE FROM ' . $this->q($this->t->hubunganAnggota) . ' WHERE user_id = ? AND hubungan_id IN (SELECT id FROM ' . $this->q($this->t->hubungan) . ' WHERE penerima_id = ?)',
                    [$userId, $o->id],
                );
            }
        });
        $this->catat($o->id, $sendiri ? self::KELUAR_SENDIRI : self::KELUARKAN, $pelakuId, $userId, '', $ip);
    }

    /**
     * Jumlah admin tetap: aktif, tidak ditangguhkan, dan tanpa tanggal berakhir. Organisasi harus selalu punya paling
     * sedikit satu.
     */
    public function jumlahAdmin(int $organisasiId): int
    {
        return (int) $this->baris(
            'SELECT COUNT(*) AS n FROM ' . $this->q($this->t->anggota) . ' WHERE organisasi_id = ? AND aktif = 1 AND peran = ?'
            . ($this->lengkap() ? ' AND ditangguhkan_pada IS NULL AND berakhir IS NULL' : ''),
            [$organisasiId, self::PERAN_ADMIN],
        )[0]['n'];
    }

    /**
     * Keanggotaan dan peran modul yang berakhir dalam $hari hari ke depan (termasuk hari ini), untuk diingatkan:
     * milik user sendiri, dan milik anggota lain di organisasi tempat user menjadi admin yang berlaku.
     *
     * @return list<array{jenis: string, organisasi_id: int, organisasi_kode: string, organisasi: string, user_id: int, user_kode: ?string, user: string, peran: ?string, berakhir: string, saya: bool}>
     *         jenis 'anggota' (keanggotaan) atau 'peran' (satu peran modul)
     */
    public function akanBerakhir(int $userId, string $lingkup, int $hari = 7): array
    {
        if (! $this->lengkap()) {
            return [];
        }
        $o     = $this->q($this->t->organisasi);
        $a     = $this->q($this->t->anggota);
        $p     = $this->q($this->t->peran);
        $u     = $this->q($this->t->user);
        $kini  = $this->hariIni();
        $batas = $this->hariKe(max(0, $hari));
        // Organisasi tempat user ini admin yang berlaku.
        $admin = "a.organisasi_id IN (SELECT m.organisasi_id FROM {$a} m WHERE m.user_id = ? AND m.aktif = 1 AND m.peran = 'admin'"
            . ' AND m.ditangguhkan_pada IS NULL AND (m.berakhir IS NULL OR m.berakhir >= ?))';
        $dasar = "FROM {$a} a JOIN {$o} o ON o.id = a.organisasi_id JOIN {$u} u ON u.id = a.user_id";
        $umum  = "o.lingkup = ? AND o.aktif = 1 AND a.aktif = 1 AND a.ditangguhkan_pada IS NULL AND (a.user_id = ? OR {$admin})";

        $hasil = [];
        $susun = static function (array $b, string $jenis) use ($userId): array {
            return [
                'jenis'           => $jenis,
                'organisasi_id'   => (int) $b['org_id'],
                'organisasi_kode' => (string) $b['org_kode'],
                'organisasi'      => (string) $b['org_nama'],
                'user_id'         => (int) $b['user_id'],
                'user_kode'       => isset($b['user_kode']) && $b['user_kode'] !== '' ? (string) $b['user_kode'] : null,
                'user'            => (string) $b['user_nama'],
                'peran'           => $jenis === 'peran' ? (string) $b['peran_modul'] : null,
                'berakhir'        => (string) self::tanggal($b['sampai']),
                'saya'            => (int) $b['user_id'] === $userId,
            ];
        };
        foreach ($this->baris(
            "SELECT o.id AS org_id, o.kode AS org_kode, o.nama AS org_nama, a.user_id, u.kode AS user_kode, u.nama AS user_nama, a.berakhir AS sampai {$dasar}"
            . " WHERE {$umum} AND a.berakhir >= ? AND a.berakhir <= ? ORDER BY a.berakhir, LOWER(u.nama)",
            [$lingkup, $userId, $userId, $kini, $kini, $batas],
        ) as $b) {
            $hasil[] = $susun($b, 'anggota');
        }
        foreach ($this->baris(
            "SELECT o.id AS org_id, o.kode AS org_kode, o.nama AS org_nama, a.user_id, u.kode AS user_kode, u.nama AS user_nama, p.peran AS peran_modul, p.berakhir AS sampai"
            . " {$dasar} JOIN {$p} p ON p.anggota_id = a.id"
            . " WHERE {$umum} AND (a.berakhir IS NULL OR a.berakhir >= ?) AND a.peran <> 'admin' AND p.berakhir >= ? AND p.berakhir <= ? ORDER BY p.berakhir, LOWER(u.nama), p.peran",
            [$lingkup, $userId, $userId, $kini, $kini, $kini, $batas],
        ) as $b) {
            if ($this->daftarIzinUntuk((int) $b['org_id'], [(string) $b['peran_modul']])->adaPeran((string) $b['peran_modul'])) {
                $hasil[] = $susun($b, 'peran');
            }
        }

        return $hasil;
    }

    /**
     * Peristiwa yang dikabarkan ke semua Admin Organisasi dalam $hari hari terakhir: anggota yang keluar sendiri,
     * Admin Website yang memasukkan dirinya sendiri, dan akses ke organisasi lain yang diatur Admin Website. Hanya organisasi tempat user ini admin yang berlaku, dan bukan
     * perbuatannya sendiri. Terbaru dulu.
     *
     * @return list<array{id: int, peristiwa: string, organisasi_kode: string, organisasi: string, user: string, pelaku: string, keterangan: string, waktu: string}>
     */
    public function kabarAdmin(int $userId, string $lingkup, int $hari = 7): array
    {
        $o = $this->q($this->t->organisasi);
        $a = $this->q($this->t->anggota);
        $r = $this->q($this->t->riwayat);
        $u = $this->q($this->t->user);
        [$syarat, $nilai] = $this->syaratBerlaku('a');

        return array_map(static fn (array $b): array => [
            'id'              => (int) $b['id'],
            'peristiwa'       => (string) $b['peristiwa'],
            'organisasi_kode' => (string) $b['org_kode'],
            'organisasi'      => (string) $b['org_nama'],
            'user'            => (string) ($b['user_nama'] ?? 'Akun yang sudah dihapus'),
            'pelaku'          => (string) ($b['pelaku_nama'] ?? 'Akun yang sudah dihapus'),
            'keterangan'      => (string) ($b['keterangan'] ?? ''),
            'waktu'           => (string) $b['waktu'],
        ], $this->baris(
            "SELECT r.id, r.peristiwa, r.keterangan, r.waktu, o.kode AS org_kode, o.nama AS org_nama, u.nama AS user_nama, p.nama AS pelaku_nama FROM {$r} r JOIN {$o} o ON o.id = r.organisasi_id"
            . " JOIN {$a} a ON a.organisasi_id = o.id AND a.user_id = ? LEFT JOIN {$u} u ON u.id = r.sasaran_id LEFT JOIN {$u} p ON p.id = r.pelaku_id"
            . " WHERE a.peran = ? AND {$syarat} AND o.aktif = 1 AND o.lingkup = ? AND r.peristiwa IN (?, ?, ?) AND r.waktu >= ? AND (r.pelaku_id IS NULL OR r.pelaku_id <> ?)"
            . ' ORDER BY r.waktu DESC, r.id DESC LIMIT 20',
            [
                $userId, self::PERAN_ADMIN, ...$nilai, $lingkup, self::KELUAR_SENDIRI, self::MASUK_SENDIRI, self::HUB_WEBSITE,
                $this->kini()->modify('-' . max(1, $hari) . ' days')->format('Y-m-d H:i:s'), $userId,
            ],
        ));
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

    /**
     * Keanggotaan yang belum dikeluarkan (boleh sedang ditangguhkan atau sudah berakhir: tetap bisa dikelola).
     *
     * @return array{id: int, peran: string, aktif: bool, berakhir: ?string, ditangguhkan: bool, status: string, berlaku: bool, peran_modul: list<string>, peran_rinci: array<string, array{berakhir: ?string, berlaku: bool}>}
     */
    private function anggotaTerdaftar(Organisasi $o, int $userId): array
    {
        $ada = $this->keanggotaan($o->id, $userId);
        if ($ada === null || ! $ada['aktif']) {
            throw new GagalOrganisasi('User ini bukan anggota organisasi.');
        }

        return $ada;
    }

    /**
     * Menolak perubahan yang membuat organisasi kehilangan admin tetap terakhirnya.
     *
     * @param array{peran: string, ditangguhkan: bool, berakhir: ?string} $ada
     */
    private function jagaAdmin(Organisasi $o, array $ada, string $pesan): void
    {
        if ($this->adminTetapTerakhir($o->id, $ada)) {
            throw new GagalOrganisasi($pesan);
        }
    }

    /**
     * Apakah keanggotaan ini satu-satunya admin tetap organisasi.
     *
     * @param array{peran: string, ditangguhkan: bool, berakhir: ?string} $ada hasil keanggotaan()
     */
    public function adminTetapTerakhir(int $organisasiId, array $ada): bool
    {
        return $ada['peran'] === self::PERAN_ADMIN && ! $ada['ditangguhkan'] && $ada['berakhir'] === null && $this->jumlahAdmin($organisasiId) <= 1;
    }

    private function wajibLengkap(): void
    {
        if (! $this->lengkap()) {
            throw new GagalOrganisasi(self::PESAN_PERLU_PASANG);
        }
    }

    /**
     * Syarat SQL keanggotaan berlaku untuk tabel anggota beralias $alias, dengan nilai yang harus diikat.
     *
     * @return array{0: string, 1: list<string>}
     */
    public function syaratBerlaku(string $alias): array
    {
        return $this->lengkap()
            ? ["{$alias}.aktif = 1 AND {$alias}.ditangguhkan_pada IS NULL AND ({$alias}.berakhir IS NULL OR {$alias}.berakhir >= ?)", [$this->hariIni()]]
            : ["{$alias}.aktif = 1", []];
    }

    /**
     * @param array<string, mixed>                                      $b     baris tabel anggota
     * @param array<string, array{berakhir: ?string, berlaku: bool}> $rinci peran modul anggota ini
     * @return array{id: int, peran: string, aktif: bool, berakhir: ?string, ditangguhkan: bool, status: string, berlaku: bool, peran_modul: list<string>, peran_rinci: array<string, array{berakhir: ?string, berlaku: bool}>}
     */
    private function susun(array $b, array $rinci): array
    {
        $aktif    = (int) $b['aktif'] === 1;
        $berakhir = self::tanggal($b['berakhir'] ?? null);
        $tangguh  = ($b['ditangguhkan_pada'] ?? null) !== null;
        $status   = match (true) {
            ! $aktif                                             => self::STATUS_KELUAR,
            $tangguh                                             => self::STATUS_TANGGUH,
            $berakhir !== null && $berakhir < $this->hariIni() => self::STATUS_BERAKHIR,
            default                                              => self::STATUS_AKTIF,
        };

        return [
            'id'           => (int) $b['id'],
            'peran'        => (string) $b['peran'],
            'aktif'        => $aktif,
            'berakhir'     => $berakhir,
            'ditangguhkan' => $tangguh,
            'status'       => $status,
            'berlaku'      => $status === self::STATUS_AKTIF,
            'peran_modul'  => array_keys(array_filter($rinci, static fn (array $r): bool => $r['berlaku'])),
            'peran_rinci'  => $rinci,
        ];
    }

    /**
     * Peran modul beberapa anggota sekaligus, urut nama peran.
     *
     * @param list<int> $anggotaId
     * @return array<int, array<string, array{berakhir: ?string, berlaku: bool}>> id anggota => peran => rincian
     */
    private function peranRinci(array $anggotaId): array
    {
        if ($anggotaId === []) {
            return [];
        }
        $lengkap = $this->lengkap();
        $kini    = $this->hariIni();
        $hasil   = [];
        foreach ($this->baris(
            'SELECT anggota_id, peran' . ($lengkap ? ', berakhir' : '') . ' FROM ' . $this->q($this->t->peran)
            . ' WHERE anggota_id IN (' . implode(', ', array_fill(0, count($anggotaId), '?')) . ') ORDER BY peran',
            $anggotaId,
        ) as $p) {
            $sampai = self::tanggal($p['berakhir'] ?? null);
            $hasil[(int) $p['anggota_id']][(string) $p['peran']] = ['berakhir' => $sampai, 'berlaku' => $sampai === null || $sampai >= $kini];
        }
        // Urutan nama peran yang sama di semua database (urutan ORDER BY bergantung pada collation).
        foreach ($hasil as &$daftar) {
            ksort($daftar);
        }
        unset($daftar);

        return $hasil;
    }

    private function sisipAnggota(int $organisasiId, int $userId, string $peran, ?string $berakhir = null): void
    {
        $this->lengkap()
            ? $this->jalankan(
                'INSERT INTO ' . $this->q($this->t->anggota) . ' (organisasi_id, user_id, peran, aktif, dibuat_pada, berakhir) VALUES (?, ?, ?, 1, ?, ?)',
                [$organisasiId, $userId, $peran, $this->sekarang(), $berakhir],
            )
            : $this->jalankan(
                'INSERT INTO ' . $this->q($this->t->anggota) . ' (organisasi_id, user_id, peran, aktif, dibuat_pada) VALUES (?, ?, ?, 1, ?)',
                [$organisasiId, $userId, $peran, $this->sekarang()],
            );
    }

    /**
     * Tanggal berakhir yang sah: null (tanpa batas) atau 'Y-m-d' yang belum lewat.
     *
     * @throws GagalOrganisasi
     */
    public function periksaTanggal(?string $tanggal): ?string
    {
        $tanggal = $tanggal === null ? '' : trim($tanggal);
        if ($tanggal === '') {
            return null;
        }
        $t = DateTimeImmutable::createFromFormat('!Y-m-d', $tanggal);
        if ($t === false || $t->format('Y-m-d') !== $tanggal) {
            throw new GagalOrganisasi('Tanggal berakhir tidak sah.');
        }
        if ($tanggal < $this->hariIni()) {
            throw new GagalOrganisasi('Tanggal berakhir tidak boleh sudah lewat.');
        }
        if (! $this->lengkap()) {
            throw new GagalOrganisasi(self::PESAN_PERLU_PASANG);
        }

        return $tanggal;
    }

    /**
     * Uraian singkat untuk riwayat: peran dasar, masa berlaku, dan peran modul.
     *
     * @param list<string> $peranModul
     */
    public static function uraianAnggota(string $peran, ?string $berakhir, array $peranModul): string
    {
        return 'peran ' . (self::LABEL_PERAN[$peran] ?? $peran) . ($berakhir !== null ? ", sampai {$berakhir}" : '') . ($peranModul !== [] ? '; ' . implode(', ', $peranModul) : '');
    }

    /** Organisasi bernama persis ini di lingkup itu (huruf besar/kecil dianggap sama). */
    public function bernama(string $lingkup, string $nama): ?Organisasi
    {
        $b = $this->baris(
            'SELECT * FROM ' . $this->q($this->t->organisasi) . ' WHERE lingkup = ? AND LOWER(nama) = ?',
            [$lingkup, mb_strtolower($nama, 'UTF-8')],
        );

        return $b === [] ? null : Organisasi::dariBaris($b[0]);
    }

    /** Organisasi lain di lingkup yang sama dengan inisial ini (huruf besar/kecil dianggap sama). */
    public function berinisial(string $lingkup, string $inisial): ?Organisasi
    {
        $b = $this->baris(
            'SELECT * FROM ' . $this->q($this->t->organisasi) . ' WHERE lingkup = ? AND LOWER(inisial) = ?',
            [$lingkup, mb_strtolower($inisial, 'UTF-8')],
        );

        return $b === [] ? null : Organisasi::dariBaris($b[0]);
    }

    /** Menambah satu catatan ke riwayat organisasi. */
    public function catat(int $organisasiId, string $peristiwa, ?int $pelakuId, ?int $sasaranId, string $keterangan, string $ip): void
    {
        $this->jalankan(
            'INSERT INTO ' . $this->q($this->t->riwayat) . ' (organisasi_id, pelaku_id, sasaran_id, peristiwa, keterangan, ip, waktu) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$organisasiId, $pelakuId, $sasaranId, $peristiwa, mb_substr($keterangan, 0, 255, 'UTF-8'), substr($ip, 0, 45), $this->sekarang()],
        );
    }

    /**
     * Inisial (mis. CJN) boleh kosong, tanpa spasi: huruf, angka, titik, tanda hubung, atau &.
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

    private function sekarang(): string
    {
        return $this->kini()->format('Y-m-d H:i:s');
    }
}
