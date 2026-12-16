<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use Closure;
use Laminas\Db\Adapter\AdapterInterface;

/**
 * Hubungan antar organisasi: PEMBERI membuka sebagian datanya untuk dilihat PENERIMA, tanpa menjadikan orang penerima
 * anggotanya. Satu arah, dan keduanya terdaftar di website yang sama.
 *
 * - Pemberi menawarkan; penerima menerima atau menolak dalam HARI_JAWAB hari. Selama belum diterima tidak ada yang
 *   terbuka.
 * - Sesudah diterima, yang boleh memakainya hanya Admin Organisasi penerima dan orang yang dipilihnya. Orang itu juga
 *   harus punya izin modul yang bersangkutan di organisasinya sendiri (lihat dipakaiOleh()).
 * - Pemberi bisa mengubah, menangguhkan, atau mencabut kapan saja; berlaku pada permintaan halaman berikutnya.
 * - Berhenti sendiri sesudah tanggal berakhir, dan selama salah satu organisasi nonaktif.
 * - Hubungan hanya memberi hak MELIHAT. Bagian mana yang dibuka diatur modulnya (CakupanHubungan).
 *
 * Setiap perubahan dicatat di riwayat kedua organisasi. Di riwayat pihak lain nama pelakunya tidak disebut, hanya
 * organisasinya. Antara dua organisasi hanya ada satu hubungan yang hidup per modul dan arah.
 */
final class KelolaHubungan
{
    use AlatDb;

    public const MENUNGGU     = 'menunggu';
    public const AKTIF        = 'aktif';
    public const DITANGGUHKAN = 'ditangguhkan';
    public const DITOLAK      = 'ditolak';
    public const DICABUT      = 'dicabut';
    public const KEDALUWARSA  = 'kedaluwarsa';
    /** Tidak disimpan di database: hubungan aktif yang tanggal berakhirnya sudah lewat. */
    public const BERAKHIR     = 'berakhir';

    public const LABEL_STATUS = [
        self::MENUNGGU     => 'Menunggu jawaban',
        self::AKTIF        => 'Aktif',
        self::DITANGGUHKAN => 'Ditangguhkan',
        self::BERAKHIR     => 'Berakhir',
        self::DITOLAK      => 'Ditolak',
        self::DICABUT      => 'Dicabut',
        self::KEDALUWARSA  => 'Tidak dijawab',
    ];

    /** Status yang masih hidup: masih bisa diubah, dan menghalangi tawaran baru yang sama. */
    private const HIDUP = [self::MENUNGGU, self::AKTIF, self::DITANGGUHKAN];

    public const HARI_JAWAB = 14;
    /** Hubungan yang sudah selesai masih tampil di daftar pemberi selama ini. */
    public const HARI_TAMPIL_SELESAI = 30;
    public const PANJANG_CATATAN_MAKS = 200;

    public const PESAN_PERLU_PASANG = 'Hubungan antar organisasi butuh tabel baru. Jalankan "php dapur pasang" dari folder inti Dapur.';

    /** @param Closure(string): CakupanHubungan $cakupan cakupan milik modul, menurut nama modulnya */
    public function __construct(
        private readonly AdapterInterface $db,
        private readonly NamaTabel $t,
        private readonly KelolaOrganisasi $kelola,
        private readonly Izin $izin,
        public readonly DaftarHubungan $daftar,
        private readonly Closure $cakupan,
    ) {
    }

    /** Ada modul yang mendaftarkan hubungan di website ini. */
    public function dipakai(): bool
    {
        return ! $this->daftar->kosong();
    }

    public function tersedia(): bool
    {
        return $this->kelola->lengkap() && $this->kelola->hubunganTersedia();
    }

    public function cakupan(string $modul): CakupanHubungan
    {
        if (! isset($this->daftar->modul[$modul])) {
            throw new GagalOrganisasi('Modul hubungan ini tidak dikenal.');
        }

        return ($this->cakupan)($modul);
    }

    // ---------------------------------------------------------------- oleh pemberi

    /**
     * Organisasi penerima dari nama atau inisial yang ditulis PERSIS (huruf besar/kecil dianggap sama). Tidak ada
     * pencarian sebagian atau daftar: itu membocorkan siapa saja yang memakai website ini.
     *
     * @throws GagalOrganisasi
     */
    public function cariPenerima(Organisasi $pemberi, string $teks): Organisasi
    {
        $teks = trim((string) preg_replace('/\s+/u', ' ', $teks));
        if ($teks === '') {
            throw new GagalOrganisasi('Tulis nama atau inisial organisasi yang diberi akses.');
        }
        $o = $this->kelola->bernama($pemberi->lingkup, $teks) ?? $this->kelola->berinisial($pemberi->lingkup, $teks);
        if ($o !== null && $o->id === $pemberi->id) {
            throw new GagalOrganisasi('Akses tidak bisa diberikan kepada organisasi sendiri.');
        }
        if ($o === null || ! $o->aktif) {
            throw new GagalOrganisasi("Tidak ada organisasi bernama atau berinisial \"{$teks}\" di website ini. Tulis namanya persis seperti yang terdaftar, misalnya lengkap dengan PT.");
        }

        return $o;
    }

    /**
     * Memeriksa tawaran baru sebelum ditinjau dan disimpan.
     *
     * @throws GagalOrganisasi
     */
    public function periksaBaru(Organisasi $pemberi, Organisasi $penerima, string $modul): void
    {
        $this->wajibTersedia();
        if (! $pemberi->aktif) {
            throw new GagalOrganisasi('Organisasi ini sedang nonaktif.');
        }
        $this->rapikan($pemberi->id);
        $ada = $this->baris(
            'SELECT status FROM ' . $this->q($this->t->hubungan) . ' WHERE pemberi_id = ? AND penerima_id = ? AND modul = ? AND status IN (?, ?, ?)',
            [$pemberi->id, $penerima->id, $modul, ...self::HIDUP],
        );
        if ($ada !== []) {
            throw new GagalOrganisasi($ada[0]['status'] === self::MENUNGGU
                ? "{$penerima->nama} sudah ditawari akses dan belum menjawab. Ubah tawaran yang ada."
                : "{$penerima->nama} sudah punya akses. Ubah akses yang ada.");
        }
    }

    /**
     * Menawarkan akses. Baru terbuka sesudah penerima menerimanya.
     *
     * @param array<string, mixed> $cakupan hasil CakupanHubungan::periksa()
     * @param string|null $berakhir   hari terakhir berlaku ('Y-m-d'), atau null untuk tanpa batas
     * @param bool        $olehWebsite dilakukan Admin Website yang bukan pengelola organisasi ini (Admin Organisasi dikabari)
     * @return array<string, mixed> lihat satu()
     * @throws GagalOrganisasi
     */
    public function beri(Organisasi $pemberi, Organisasi $penerima, string $modul, string $jenis, string $tingkat, array $cakupan, ?string $berakhir, string $catatan, int $pelakuId, string $ip = '', bool $olehWebsite = false): array
    {
        $this->daftar->periksa($modul, $jenis, $tingkat);
        $berakhir = $this->kelola->periksaTanggal($berakhir);
        $catatan  = self::periksaCatatan($catatan);
        if ($penerima->id === $pemberi->id || $penerima->lingkup !== $pemberi->lingkup || ! $penerima->aktif) {
            throw new GagalOrganisasi('Organisasi penerima tidak sah.');
        }
        $kode = KelolaOrganisasi::kode();
        $this->transaksiDb(function () use ($pemberi, $penerima, $modul, $jenis, $tingkat, $cakupan, $berakhir, $catatan, $pelakuId, $ip, $olehWebsite, $kode): void {
            $this->periksaBaru($pemberi, $penerima, $modul);
            $this->jalankan(
                'INSERT INTO ' . $this->q($this->t->hubungan)
                . ' (kode, pemberi_id, penerima_id, modul, jenis, tingkat, status, berakhir, catatan, dibuat_oleh, dibuat_pada, kedaluwarsa_pada) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$kode, $pemberi->id, $penerima->id, $modul, $jenis, $tingkat, self::MENUNGGU, $berakhir, $catatan === '' ? null : $catatan, $pelakuId, $this->sekarang(), $this->batasJawab()],
            );
            $id = (int) $this->baris('SELECT id FROM ' . $this->q($this->t->hubungan) . ' WHERE kode = ?', [$kode])[0]['id'];
            $this->cakupan($modul)->simpan($id, $cakupan);
            $this->catatDua($this->wajib($kode), KelolaOrganisasi::HUB_BERI, true, $pelakuId, $ip, $olehWebsite);
        });

        return $this->wajib($kode);
    }

    /**
     * Mengubah tingkat, cakupan, masa berlaku, dan catatan. Langsung berlaku. Jenis hubungannya tetap.
     *
     * @param array<string, mixed> $cakupan
     * @throws GagalOrganisasi
     */
    public function ubah(Organisasi $pemberi, string $kode, string $tingkat, array $cakupan, ?string $berakhir, string $catatan, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $h = $this->milikPemberi($pemberi, $kode);
        if (! in_array($h['status'], [...self::HIDUP, self::BERAKHIR], true)) {
            throw new GagalOrganisasi('Akses ini sudah selesai dan tidak bisa diubah. Berikan akses baru.');
        }
        $this->daftar->periksa($h['modul'], $h['jenis'], $tingkat);
        // Tanggal yang tidak diubah tidak diperiksa lagi: tanggal itu boleh saja sudah lewat.
        $berakhir = $berakhir === $h['berakhir'] ? $berakhir : $this->kelola->periksaTanggal($berakhir);
        $catatan  = self::periksaCatatan($catatan);
        $this->transaksiDb(function () use ($h, $tingkat, $cakupan, $berakhir, $catatan, $pelakuId, $ip, $olehWebsite): void {
            $this->jalankan(
                'UPDATE ' . $this->q($this->t->hubungan) . ' SET tingkat = ?, berakhir = ?, catatan = ?, diubah_pada = ? WHERE id = ?',
                [$tingkat, $berakhir, $catatan === '' ? null : $catatan, $this->sekarang(), $h['id']],
            );
            $this->cakupan($h['modul'])->simpan($h['id'], $cakupan);
            $this->catatDua($this->wajib($h['kode']), KelolaOrganisasi::HUB_UBAH, true, $pelakuId, $ip, $olehWebsite);
        });
    }

    /** Menangguhkan: akses tertutup, tetapi pengaturan dan pemakainya tetap tersimpan. @throws GagalOrganisasi */
    public function tangguhkan(Organisasi $pemberi, string $kode, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $this->pindahStatus($pemberi, $kode, [self::AKTIF, self::BERAKHIR], self::DITANGGUHKAN, KelolaOrganisasi::HUB_TANGGUH, 'Hanya akses yang aktif bisa ditangguhkan.', $pelakuId, $ip, $olehWebsite);
    }

    /** @throws GagalOrganisasi */
    public function lanjutkan(Organisasi $pemberi, string $kode, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $this->pindahStatus($pemberi, $kode, [self::DITANGGUHKAN], self::AKTIF, KelolaOrganisasi::HUB_LANJUT, 'Akses ini tidak sedang ditangguhkan.', $pelakuId, $ip, $olehWebsite);
    }

    /** Mencabut akses, atau membatalkan tawaran yang belum dijawab. Tidak bisa dihidupkan lagi. @throws GagalOrganisasi */
    public function cabut(Organisasi $pemberi, string $kode, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $this->pindahStatus($pemberi, $kode, [...self::HIDUP, self::BERAKHIR], self::DICABUT, KelolaOrganisasi::HUB_CABUT, 'Akses ini sudah selesai.', $pelakuId, $ip, $olehWebsite);
    }

    /** Menawarkan lagi akses yang tidak dijawab sampai batasnya. @throws GagalOrganisasi */
    public function kirimUlang(Organisasi $pemberi, string $kode, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $h = $this->milikPemberi($pemberi, $kode);
        if ($h['status'] !== self::KEDALUWARSA) {
            throw new GagalOrganisasi('Tawaran ini masih menunggu atau sudah selesai.');
        }
        if ($h['berakhir'] !== null && $h['berakhir'] < $this->kelola->hariIni()) {
            throw new GagalOrganisasi('Masa berlaku yang ditawarkan sudah lewat. Berikan akses baru dengan tanggal baru.');
        }
        $this->transaksiDb(function () use ($pemberi, $h, $pelakuId, $ip, $olehWebsite): void {
            $this->periksaBaru($pemberi, $h['penerima'], $h['modul']);
            $this->jalankan(
                'UPDATE ' . $this->q($this->t->hubungan) . ' SET status = ?, kedaluwarsa_pada = ?, diputuskan_pada = NULL WHERE id = ?',
                [self::MENUNGGU, $this->batasJawab(), $h['id']],
            );
            $this->catatDua($h, KelolaOrganisasi::HUB_ULANG, true, $pelakuId, $ip, $olehWebsite);
        });
    }

    /**
     * Akses yang diberikan organisasi ini: yang masih hidup, dan yang selesai belum lama. Yang hidup dulu, urut nama.
     *
     * @return list<array<string, mixed>>
     */
    public function diberikan(Organisasi $pemberi): array
    {
        if (! $this->tersedia()) {
            return [];
        }
        $this->rapikan($pemberi->id);

        return $this->susunDaftar(
            'pemberi_id = ? AND (status IN (?, ?, ?) OR diputuskan_pada >= ?)',
            [$pemberi->id, ...self::HIDUP, $this->sejak(self::HARI_TAMPIL_SELESAI)],
            'penerima',
        );
    }

    // ---------------------------------------------------------------- oleh penerima

    /** Akses yang diterima organisasi ini dan masih hidup. @return list<array<string, mixed>> */
    public function diterima(Organisasi $penerima): array
    {
        if (! $this->tersedia()) {
            return [];
        }
        $this->rapikan(null, $penerima->id);

        return $this->susunDaftar('penerima_id = ? AND status IN (?, ?, ?)', [$penerima->id, ...self::HIDUP], 'pemberi');
    }

    /** @throws GagalOrganisasi */
    public function terima(Organisasi $penerima, string $kode, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $h = $this->milikPenerima($penerima, $kode);
        if ($h['berakhir'] !== null && $h['berakhir'] < $this->kelola->hariIni()) {
            throw new GagalOrganisasi("Masa berlaku yang ditawarkan sudah lewat. Minta {$h['pemberi']->nama} memperpanjangnya.");
        }
        $this->jawab($h, self::AKTIF, KelolaOrganisasi::HUB_TERIMA, $pelakuId, $ip, $olehWebsite);
    }

    /** @throws GagalOrganisasi */
    public function tolak(Organisasi $penerima, string $kode, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $this->jawab($this->milikPenerima($penerima, $kode), self::DITOLAK, KelolaOrganisasi::HUB_TOLAK, $pelakuId, $ip, $olehWebsite);
    }

    /**
     * Anggota penerima yang dipilih memakai akses ini. Admin Organisasi tidak perlu dipilih.
     *
     * @return list<int>
     */
    public function pemakai(int $hubunganId): array
    {
        return array_map('intval', array_column($this->baris('SELECT user_id FROM ' . $this->q($this->t->hubunganAnggota) . ' WHERE hubungan_id = ? ORDER BY user_id', [$hubunganId]), 'user_id'));
    }

    /**
     * Mengganti daftar pemakai. $userId berisi nomor anggota penerima; yang bukan anggota ditolak.
     *
     * @param list<int> $userId
     * @throws GagalOrganisasi
     */
    public function aturPemakai(Organisasi $penerima, string $kode, array $userId, int $pelakuId, string $ip = '', bool $olehWebsite = false): void
    {
        $h = $this->milik($penerima, $kode, 'penerima');
        if (! in_array($h['status'], [self::AKTIF, self::DITANGGUHKAN, self::BERAKHIR], true)) {
            throw new GagalOrganisasi('Terima aksesnya dulu sebelum memilih pemakainya.');
        }
        $anggota = array_column($this->kelola->anggota($penerima->id), null, 'user_id');
        $userId  = array_values(array_unique($userId));
        foreach ($userId as $id) {
            if (! isset($anggota[$id])) {
                throw new GagalOrganisasi('Ada orang yang dipilih tetapi bukan anggota organisasi ini.');
            }
        }
        $lama   = $this->pemakai($h['id']);
        $tambah = array_diff($userId, $lama);
        $buang  = array_diff($lama, $userId);
        if ($tambah === [] && $buang === []) {
            return;
        }
        $this->transaksiDb(function () use ($h, $tambah, $buang, $pelakuId, $ip, $olehWebsite): void {
            foreach ($buang as $id) {
                $this->jalankan('DELETE FROM ' . $this->q($this->t->hubunganAnggota) . ' WHERE hubungan_id = ? AND user_id = ?', [$h['id'], $id]);
            }
            foreach ($tambah as $id) {
                $this->jalankan('INSERT INTO ' . $this->q($this->t->hubunganAnggota) . ' (hubungan_id, user_id, dibuat_pada) VALUES (?, ?, ?)', [$h['id'], $id, $this->sekarang()]);
            }
            // Siapa orangnya hanya dicatat di riwayat penerima; pemberi cukup melihat jumlahnya.
            foreach ($tambah as $id) {
                $this->kelola->catat($h['penerima']->id, KelolaOrganisasi::HUB_ORANG, $pelakuId, $id, 'boleh memakai akses dari ' . $h['pemberi']->nama . ($olehWebsite ? ' (oleh Admin Website)' : ''), $ip);
            }
            foreach ($buang as $id) {
                $this->kelola->catat($h['penerima']->id, KelolaOrganisasi::HUB_ORANG, $pelakuId, $id, 'tidak lagi memakai akses dari ' . $h['pemberi']->nama . ($olehWebsite ? ' (oleh Admin Website)' : ''), $ip);
            }
        });
    }

    // ---------------------------------------------------------------- pemakaian oleh modul

    /**
     * Hubungan yang boleh dipakai user ini SEKARANG atas nama $penerima, untuk satu modul. Inilah satu-satunya jalan
     * modul mengetahui data organisasi lain mana yang boleh dibaca. Syaratnya semua harus benar: hubungan aktif dan
     * belum berakhir, kedua organisasi aktif, keanggotaan user berlaku, ia Admin Organisasi atau dipilih, dan ia punya
     * izin modul itu di organisasinya sendiri.
     *
     * @return list<array{id: int, kode: string, pemberi: Organisasi, jenis: string, tingkat: string, berakhir: ?string, terakhir_dipakai: ?string}>
     */
    public function dipakaiOleh(int $userId, Organisasi $penerima, string $modul): array
    {
        $m = $this->daftar->modul[$modul] ?? null;
        if ($m === null || ! $penerima->aktif || ! $this->tersedia() || ! $this->izin->boleh($userId, $penerima, $m['izin'])) {
            return [];
        }
        $semua = $this->izin->adalahAdmin($userId, $penerima);
        $h     = $this->q($this->t->hubungan);
        $p     = $this->q($this->t->hubunganAnggota);
        $hasil = [];
        foreach ($this->baris(
            "SELECT h.* FROM {$h} h WHERE h.penerima_id = ? AND h.modul = ? AND h.status = ? AND (h.berakhir IS NULL OR h.berakhir >= ?)"
            . ($semua ? '' : " AND EXISTS (SELECT 1 FROM {$p} p WHERE p.hubungan_id = h.id AND p.user_id = ?)") . ' ORDER BY h.id',
            [$penerima->id, $modul, self::AKTIF, $this->kelola->hariIni(), ...($semua ? [] : [$userId])],
        ) as $b) {
            $pemberi = $this->kelola->cariId((int) $b['pemberi_id']);
            // Jenis atau tingkat yang tidak lagi didaftarkan modul tidak membuka apa pun.
            if ($pemberi === null || ! $pemberi->aktif || $pemberi->lingkup !== $penerima->lingkup || ! in_array($b['tingkat'], $m['jenis'][$b['jenis']]['tingkat'] ?? [], true)) {
                continue;
            }
            $hasil[] = [
                'id'               => (int) $b['id'],
                'kode'             => (string) $b['kode'],
                'pemberi'          => $pemberi,
                'jenis'            => (string) $b['jenis'],
                'tingkat'          => (string) $b['tingkat'],
                'berakhir'         => self::tanggal($b['berakhir']),
                'terakhir_dipakai' => isset($b['terakhir_dipakai']) ? (string) $b['terakhir_dipakai'] : null,
            ];
        }
        usort($hasil, static fn (array $x, array $y): int => strcasecmp($x['pemberi']->nama, $y['pemberi']->nama));

        return $hasil;
    }

    /**
     * Mencatat bahwa data sebuah hubungan baru saja dibaca (paling sering sekali sejam). Dipanggil modul.
     *
     * @param array{id: int, terakhir_dipakai: ?string} $h hasil dipakaiOleh()
     */
    public function tandaiDipakai(array $h): void
    {
        if ($h['terakhir_dipakai'] === null || $h['terakhir_dipakai'] < $this->kelola->kini()->modify('-1 hour')->format('Y-m-d H:i:s')) {
            $this->jalankan('UPDATE ' . $this->q($this->t->hubungan) . ' SET terakhir_dipakai = ? WHERE id = ?', [$this->sekarang(), $h['id']]);
        }
    }

    // ---------------------------------------------------------------- kabar untuk lonceng

    /**
     * Yang perlu diketahui seorang Admin Organisasi: tawaran yang menunggu jawabannya, jawaban atas tawaran
     * organisasinya, akses yang diterima lalu ditangguhkan atau dicabut, dan yang segera berakhir.
     *
     * @return list<array{apa: string, organisasi: Organisasi, hubungan: array<string, mixed>}>
     *         apa: 'tawaran', 'dijawab', 'ditutup', atau 'berakhir'
     */
    public function kabar(int $userId, string $lingkup, int $hari = 7): array
    {
        if (! $this->dipakai() || ! $this->tersedia()) {
            return [];
        }
        $hasil = [];
        $sejak = $this->sejak($hari);
        $batas = $this->kelola->hariKe($hari);
        $kini  = $this->kelola->hariIni();
        foreach ($this->kelola->untukUser($userId, $lingkup) as $m) {
            if ($m['peran'] !== KelolaOrganisasi::PERAN_ADMIN) {
                continue;
            }
            $o = $m['organisasi'];
            $this->rapikan(null, $o->id);
            foreach ($this->susunDaftar('(pemberi_id = ? OR penerima_id = ?) AND (status IN (?, ?, ?) OR diputuskan_pada >= ?)', [$o->id, $o->id, ...self::HIDUP, $sejak], 'pemberi', false) as $h) {
                $terima = $h['penerima']->id === $o->id;
                $baru   = $h['diputuskan_pada'] !== null && $h['diputuskan_pada'] >= $sejak;
                $segera = $h['status'] === self::AKTIF && $h['berakhir'] !== null && $h['berakhir'] >= $kini && $h['berakhir'] <= $batas;
                $apa    = match (true) {
                    $terima && $h['status'] === self::MENUNGGU                                              => 'tawaran',
                    $segera                                                                                 => 'berakhir',
                    ! $terima && $baru && in_array($h['status'], [self::AKTIF, self::DITOLAK], true)        => 'dijawab',
                    $terima && $baru && in_array($h['status'], [self::DITANGGUHKAN, self::DICABUT], true)   => 'ditutup',
                    default                                                                                 => null,
                };
                if ($apa !== null) {
                    $hasil[] = ['apa' => $apa, 'organisasi' => $o, 'hubungan' => $h];
                }
            }
        }

        return $hasil;
    }

    // ---------------------------------------------------------------- bagian dalam

    /**
     * Satu hubungan menurut kodenya. Pemanggil wajib memastikan organisasinya salah satu pihak.
     *
     * @return array{id: int, kode: string, pemberi: Organisasi, penerima: Organisasi, modul: string, jenis: string, tingkat: string, status: string, berakhir: ?string, catatan: string, dibuat_pada: string, kedaluwarsa_pada: string, diputuskan_pada: ?string, terakhir_dipakai: ?string, pemakai: int, cakupan: string, berlaku: bool}|null
     */
    public function satu(string $kode): ?array
    {
        if (! KelolaOrganisasi::kodeSah($kode) || ! $this->tersedia()) {
            return null;
        }

        return $this->susunDaftar('kode = ?', [$kode], 'pemberi')[0] ?? null;
    }

    /** Menutup tawaran yang tidak dijawab sampai batasnya. */
    public function rapikan(?int $pemberiId = null, ?int $penerimaId = null): void
    {
        foreach ($this->susunDaftar(
            ($pemberiId !== null ? 'pemberi_id' : 'penerima_id') . ' = ? AND status = ? AND kedaluwarsa_pada < ?',
            [$pemberiId ?? $penerimaId, self::MENUNGGU, $this->sekarang()],
            'pemberi',
            false,
        ) as $h) {
            $this->transaksiDb(function () use ($h): void {
                $this->tulisStatus($h['id'], self::KEDALUWARSA, null);
                $this->kelola->catat($h['pemberi']->id, KelolaOrganisasi::HUB_LEWAT, null, null, $h['penerima']->nama, '');
                $this->kelola->catat($h['penerima']->id, KelolaOrganisasi::HUB_LEWAT, null, null, 'dari ' . $h['pemberi']->nama, '');
            });
        }
    }

    /**
     * @param list<mixed> $nilai
     * @param bool $lengkap ikut membaca jumlah pemakai dan ringkasan cakupan
     * @return list<array<string, mixed>>
     */
    private function susunDaftar(string $syarat, array $nilai, string $urut, bool $lengkap = true): array
    {
        $kini  = $this->kelola->hariIni();
        $org   = [];
        $ambil = function (int $id) use (&$org): Organisasi {
            return $org[$id] ??= $this->kelola->cariId($id) ?? throw new GagalOrganisasi('Organisasi tidak ditemukan.');
        };
        $hasil = [];
        foreach ($this->baris('SELECT * FROM ' . $this->q($this->t->hubungan) . " WHERE {$syarat} ORDER BY id DESC", $nilai) as $b) {
            $berakhir = self::tanggal($b['berakhir']);
            $status   = (string) $b['status'];
            if ($status === self::AKTIF && $berakhir !== null && $berakhir < $kini) {
                $status = self::BERAKHIR;
            }
            $h = [
                'id'               => (int) $b['id'],
                'kode'             => (string) $b['kode'],
                'pemberi'          => $ambil((int) $b['pemberi_id']),
                'penerima'         => $ambil((int) $b['penerima_id']),
                'modul'            => (string) $b['modul'],
                'jenis'            => (string) $b['jenis'],
                'tingkat'          => (string) $b['tingkat'],
                'status'           => $status,
                'berakhir'         => $berakhir,
                'catatan'          => (string) ($b['catatan'] ?? ''),
                'dibuat_pada'      => (string) $b['dibuat_pada'],
                'kedaluwarsa_pada' => (string) $b['kedaluwarsa_pada'],
                'diputuskan_pada'  => isset($b['diputuskan_pada']) ? (string) $b['diputuskan_pada'] : null,
                'terakhir_dipakai' => isset($b['terakhir_dipakai']) ? (string) $b['terakhir_dipakai'] : null,
                'pemakai'          => 0,
                'cakupan'          => '',
            ];
            $h['berlaku'] = $status === self::AKTIF && $h['pemberi']->aktif && $h['penerima']->aktif;
            if ($lengkap) {
                $h['pemakai'] = $this->jumlahPemakai($h['id'], $h['penerima']->id);
                $h['cakupan'] = isset($this->daftar->modul[$h['modul']]) ? $this->cakupan($h['modul'])->ringkasan($h['pemberi'], $h['id']) : '';
            }
            $hasil[] = $h;
        }
        $selesai = static fn (array $h): int => in_array($h['status'], [self::DITOLAK, self::DICABUT, self::KEDALUWARSA], true) ? 1 : 0;
        usort($hasil, static fn (array $x, array $y): int => [$selesai($x), mb_strtolower($x[$urut]->nama, 'UTF-8')] <=> [$selesai($y), mb_strtolower($y[$urut]->nama, 'UTF-8')]);

        return $hasil;
    }

    /** Orang yang bisa memakai sebuah hubungan: Admin Organisasi penerima dan yang dipilih, yang keanggotaannya berlaku. */
    private function jumlahPemakai(int $hubunganId, int $penerimaId): int
    {
        [$syarat, $nilai] = $this->kelola->syaratBerlaku('a');

        return (int) $this->baris(
            'SELECT COUNT(*) AS n FROM ' . $this->q($this->t->anggota) . " a WHERE a.organisasi_id = ? AND {$syarat} AND (a.peran = ? OR a.user_id IN (SELECT user_id FROM "
            . $this->q($this->t->hubunganAnggota) . ' WHERE hubungan_id = ?))',
            [$penerimaId, ...$nilai, KelolaOrganisasi::PERAN_ADMIN, $hubunganId],
        )[0]['n'];
    }

    /** @param list<string> $dari */
    private function pindahStatus(Organisasi $pemberi, string $kode, array $dari, string $ke, string $peristiwa, string $galat, int $pelakuId, string $ip, bool $olehWebsite): void
    {
        $h = $this->milikPemberi($pemberi, $kode);
        if (! in_array($h['status'], $dari, true)) {
            throw new GagalOrganisasi($galat);
        }
        $this->transaksiDb(function () use ($h, $ke, $peristiwa, $pelakuId, $ip, $olehWebsite): void {
            $this->tulisStatus($h['id'], $ke, $pelakuId, $ke === self::AKTIF);
            $this->catatDua($h, $peristiwa, true, $pelakuId, $ip, $olehWebsite);
        });
    }

    /** @param array<string, mixed> $h */
    private function jawab(array $h, string $status, string $peristiwa, int $pelakuId, string $ip, bool $olehWebsite): void
    {
        if ($h['status'] !== self::MENUNGGU) {
            throw new GagalOrganisasi('Tawaran ini sudah dijawab atau dibatalkan.');
        }
        $this->transaksiDb(function () use ($h, $status, $peristiwa, $pelakuId, $ip, $olehWebsite): void {
            $this->tulisStatus($h['id'], $status, $pelakuId);
            $this->catatDua($h, $peristiwa, false, $pelakuId, $ip, $olehWebsite);
        });
    }

    private function tulisStatus(int $id, string $status, ?int $pelakuId, bool $lanjut = false): void
    {
        // Melanjutkan akses yang ditangguhkan bukan jawaban baru, jadi tidak dikabarkan sebagai "akses diterima".
        $sekarang = $lanjut ? null : $this->sekarang();
        $this->jalankan(
            'UPDATE ' . $this->q($this->t->hubungan) . ' SET status = ?, diputuskan_oleh = ?, diputuskan_pada = ? WHERE id = ?',
            [$status, $pelakuId, $sekarang, $id],
        );
    }

    /**
     * Mencatat satu peristiwa di riwayat kedua organisasi. Nama pelaku hanya ada di riwayat organisasinya sendiri.
     *
     * @param array<string, mixed> $h
     * @param bool $pemberi pelakunya bertindak untuk pemberi (selain itu untuk penerima)
     */
    private function catatDua(array $h, string $peristiwa, bool $pemberi, int $pelakuId, string $ip, bool $olehWebsite): void
    {
        $isi = implode(' · ', array_filter([
            $this->daftar->labelJenis($h['modul'], $h['jenis']) . ', ' . strtolower($this->daftar->labelTingkat($h['modul'], $h['tingkat'])),
            $h['cakupan'],
            $h['berakhir'] !== null ? 'sampai ' . $h['berakhir'] : 'tanpa batas waktu',
        ]));
        $sendiri = $pemberi ? $h['pemberi'] : $h['penerima'];
        $lain    = $pemberi ? $h['penerima'] : $h['pemberi'];
        $arah    = static fn (bool $oPemberi, Organisasi $o): string => ($oPemberi ? 'untuk ' : 'dari ') . $o->nama;

        $this->kelola->catat(
            $sendiri->id,
            $olehWebsite ? KelolaOrganisasi::HUB_WEBSITE : $peristiwa,
            $pelakuId,
            null,
            ($olehWebsite ? KelolaOrganisasi::LABEL_PERISTIWA[$peristiwa] . ' ' : '') . $arah($pemberi, $lain) . ' · ' . $isi,
            $ip,
        );
        $this->kelola->catat($lain->id, $peristiwa, null, null, $arah(! $pemberi, $sendiri) . ' · ' . $isi, '');
    }

    /** @return array<string, mixed> */
    private function milikPemberi(Organisasi $pemberi, string $kode): array
    {
        $this->rapikan($pemberi->id);

        return $this->milik($pemberi, $kode, 'pemberi');
    }

    /** @return array<string, mixed> */
    private function milikPenerima(Organisasi $penerima, string $kode): array
    {
        $this->rapikan(null, $penerima->id);

        return $this->milik($penerima, $kode, 'penerima');
    }

    /** @return array<string, mixed> */
    private function milik(Organisasi $o, string $kode, string $pihak): array
    {
        $this->wajibTersedia();
        $h = $this->satu($kode);
        if ($h === null || $h[$pihak]->id !== $o->id) {
            throw new GagalOrganisasi('Akses ini tidak ditemukan.');
        }

        return $h;
    }

    /** @return array<string, mixed> */
    private function wajib(string $kode): array
    {
        return $this->satu($kode) ?? throw new GagalOrganisasi('Akses ini tidak ditemukan.');
    }

    private static function periksaCatatan(string $catatan): string
    {
        $catatan = trim((string) preg_replace('/\s+/u', ' ', $catatan));
        if (mb_strlen($catatan, 'UTF-8') > self::PANJANG_CATATAN_MAKS) {
            throw new GagalOrganisasi(sprintf('Catatan paling panjang %d karakter.', self::PANJANG_CATATAN_MAKS));
        }

        return $catatan;
    }

    private function sekarang(): string
    {
        return $this->kelola->kini()->format('Y-m-d H:i:s');
    }

    private function sejak(int $hari): string
    {
        return $this->kelola->kini()->modify('-' . max(1, $hari) . ' days')->format('Y-m-d H:i:s');
    }

    private function batasJawab(): string
    {
        return $this->kelola->kini()->modify('+' . self::HARI_JAWAB . ' days')->format('Y-m-d H:i:s');
    }

    private function wajibTersedia(): void
    {
        if (! $this->tersedia()) {
            throw new GagalOrganisasi(self::PESAN_PERLU_PASANG);
        }
    }
}
