<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

use AdeMS\Dapur\Database\IdBaru;
use Laminas\Db\Adapter\AdapterInterface;
use Throwable;

/**
 * Peran buatan organisasi: kumpulan izin yang disusun sendiri oleh admin organisasi, di samping peran bawaan modul.
 *
 * Di daftar peran anggota dan undangan, peran buatan tercatat sebagai 'buatan:<kode>' (lihat DaftarIzin::BUATAN), jadi
 * masa berlaku, undangan, dan penggabungan akun berlaku sama seperti untuk peran bawaan. Isinya dibaca dari database
 * setiap kali hak dihitung, sehingga perubahan langsung berlaku bagi semua pemegangnya.
 *
 * Izin baru dari pembaruan modul TIDAK masuk sendiri ke peran yang sudah ada. Nama semua izin yang dikenal saat peran
 * terakhir disimpan ikut dicatat, agar halaman Peran bisa menandai izin yang datang sesudahnya.
 *
 * Kelas ini tidak memeriksa siapa yang meminta; halaman Peran memastikan pemohon mengelola organisasi itu.
 */
final class KelolaPeran
{
    use AlatDb;

    public const PANJANG_NAMA_MAKS       = 60;
    public const PANJANG_KETERANGAN_MAKS = 200;
    /** Cukup untuk organisasi mana pun; mencegah daftar yang tidak terbatas. */
    public const JUMLAH_MAKS             = 50;

    public const PESAN_PERLU_PASANG = 'Peran buatan butuh pembaruan tabel. Jalankan "php dapur pasang" dari folder inti Dapur.';

    public function __construct(
        private readonly AdapterInterface $db,
        private readonly NamaTabel $t,
        private readonly KelolaOrganisasi $kelola,
    ) {
    }

    public function tersedia(): bool
    {
        return $this->kelola->peranBuatanTersedia();
    }

    /**
     * Peran buatan satu organisasi, urut nama.
     *
     * @return list<array{peran: string, kode: string, nama: string, keterangan: string, izin: list<string>, izin_baru: list<string>, anggota: list<string>, undangan: list<string>}>
     *         izin_baru = izin yang didaftarkan modul sesudah peran ini terakhir disimpan; anggota dan undangan = nama
     *         pemegangnya (undangan yang masih menunggu)
     */
    public function daftar(Organisasi $o): array
    {
        if (! $this->tersedia()) {
            return [];
        }

        $semua  = $this->kelola->daftarIzin();
        $izin   = $this->kelola->daftarIzin($o->id);
        $pakai  = $this->pemakai($o);
        $hasil  = [];
        foreach ($this->baris('SELECT kode, nama, keterangan, izin_dikenal FROM ' . $this->q($this->t->peranBuatan) . ' WHERE organisasi_id = ? ORDER BY LOWER(nama)', [$o->id]) as $b) {
            $peran   = DaftarIzin::BUATAN . $b['kode'];
            $dikenal = json_decode((string) ($b['izin_dikenal'] ?? ''), true);
            $hasil[] = [
                'peran'      => $peran,
                'kode'       => (string) $b['kode'],
                'nama'       => (string) $b['nama'],
                'keterangan' => (string) ($b['keterangan'] ?? ''),
                'izin'       => $izin->peran[$peran]['izin'] ?? [],
                'izin_baru'  => is_array($dikenal) ? array_values(array_diff(array_keys($semua->izin), $dikenal)) : [],
                'anggota'    => $pakai[$peran]['anggota'] ?? [],
                'undangan'   => $pakai[$peran]['undangan'] ?? [],
            ];
        }

        return $hasil;
    }

    /** @return array{peran: string, kode: string, nama: string, keterangan: string, izin: list<string>, izin_baru: list<string>, anggota: list<string>, undangan: list<string>}|null */
    public function satu(Organisasi $o, string $kode): ?array
    {
        foreach ($this->daftar($o) as $p) {
            if ($p['kode'] === $kode) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Membuat peran baru ($kode null) atau mengganti nama dan isi peran yang ada.
     *
     * @param array<mixed> $izin nama izin; izin yang dibutuhkan izin lain (mis. melihat untuk mengubah) ikut ditambahkan
     * @return string kode peran
     * @throws GagalOrganisasi
     */
    public function simpan(Organisasi $o, ?string $kode, string $nama, string $keterangan, array $izin, ?int $pelakuId, string $ip = ''): string
    {
        $this->wajibTersedia();
        $nama       = trim((string) preg_replace('/\s+/u', ' ', $nama));
        $keterangan = trim((string) preg_replace('/\s+/u', ' ', $keterangan));
        if ($nama === '' || mb_strlen($nama, 'UTF-8') > self::PANJANG_NAMA_MAKS) {
            throw new GagalOrganisasi('Nama peran wajib diisi, paling panjang ' . self::PANJANG_NAMA_MAKS . ' karakter.');
        }
        if (mb_strlen($keterangan, 'UTF-8') > self::PANJANG_KETERANGAN_MAKS) {
            throw new GagalOrganisasi('Keterangan peran paling panjang ' . self::PANJANG_KETERANGAN_MAKS . ' karakter.');
        }

        $semua = $this->kelola->daftarIzin();
        foreach ($izin as $i) {
            if (! is_string($i) || ! isset($semua->izin[$i])) {
                throw new GagalOrganisasi('Izin ' . (is_string($i) ? $i : '?') . ' tidak dikenal.');
            }
        }
        $izin = $semua->denganKebutuhan(array_values($izin));
        if ($izin === []) {
            throw new GagalOrganisasi('Pilih paling sedikit satu izin.');
        }

        $daftar = $this->daftar($o);
        $lama   = null;
        foreach ($daftar as $p) {
            if ($p['kode'] === $kode) {
                $lama = $p;
            } elseif (mb_strtolower($p['nama'], 'UTF-8') === mb_strtolower($nama, 'UTF-8')) {
                throw new GagalOrganisasi("Peran \"{$p['nama']}\" sudah ada.");
            }
        }
        if ($kode !== null && $lama === null) {
            throw new GagalOrganisasi('Peran itu tidak ditemukan. Mungkin sudah dihapus.');
        }
        if ($kode === null && count($daftar) >= self::JUMLAH_MAKS) {
            throw new GagalOrganisasi('Satu organisasi paling banyak punya ' . self::JUMLAH_MAKS . ' peran buatan.');
        }

        $dikenal = json_encode(array_keys($semua->izin), JSON_THROW_ON_ERROR);
        $waktu   = $this->kelola->kini()->format('Y-m-d H:i:s');
        $tabel   = $this->q($this->t->peranBuatan);
        $this->transaksiDb(function () use ($o, &$kode, $nama, $keterangan, $izin, $pelakuId, $dikenal, $waktu, $tabel): void {
            if ($kode === null) {
                $kode = KelolaOrganisasi::kode();
                $this->jalankan(
                    "INSERT INTO {$tabel} (organisasi_id, kode, nama, keterangan, izin_dikenal, dibuat_oleh, dibuat_pada) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [$o->id, $kode, $nama, $keterangan !== '' ? $keterangan : null, $dikenal, $pelakuId, $waktu],
                );
                $id = IdBaru::dari($this->db);
            } else {
                $id = (int) $this->baris("SELECT id FROM {$tabel} WHERE organisasi_id = ? AND kode = ?", [$o->id, $kode])[0]['id'];
                $this->jalankan("UPDATE {$tabel} SET nama = ?, keterangan = ?, izin_dikenal = ?, diubah_pada = ? WHERE id = ?", [$nama, $keterangan !== '' ? $keterangan : null, $dikenal, $waktu, $id]);
                $this->jalankan('DELETE FROM ' . $this->q($this->t->peranIzin) . ' WHERE peran_id = ?', [$id]);
            }
            foreach ($izin as $i) {
                $this->jalankan('INSERT INTO ' . $this->q($this->t->peranIzin) . ' (peran_id, izin) VALUES (?, ?)', [$id, $i]);
            }
        });
        $this->kelola->lupakanPeranBuatan($o->id);
        $tulis = static fn (array $izin): string => implode(', ', array_map(static fn (string $i): string => $semua->labelIzin[$i] ?? $i, $izin));

        if ($lama === null) {
            $this->kelola->catat($o->id, KelolaOrganisasi::PERAN_BUAT, $pelakuId, null, "{$nama}: " . $tulis($izin), $ip);
        } else {
            $ubah = array_filter([
                $lama['nama'] !== $nama ? "{$lama['nama']} -> {$nama}" : $nama,
                ($t = array_diff($izin, $lama['izin'])) !== [] ? 'ditambah: ' . $tulis($t) : '',
                ($k = array_diff($lama['izin'], $izin)) !== [] ? 'dicabut: ' . $tulis($k) : '',
            ]);
            if ($lama['nama'] !== $nama || $t !== [] || $k !== [] || $lama['keterangan'] !== $keterangan) {
                $this->kelola->catat($o->id, KelolaOrganisasi::PERAN_UBAH, $pelakuId, null, implode('; ', $ubah), $ip);
            }
        }

        return (string) $kode;
    }

    /**
     * Menghapus peran yang tidak dipakai lagi.
     *
     * @throws GagalOrganisasi bila masih diberikan kepada anggota atau ditawarkan di undangan yang menunggu
     */
    public function hapus(Organisasi $o, string $kode, ?int $pelakuId, string $ip = ''): void
    {
        $this->wajibTersedia();
        $p = $this->satu($o, $kode) ?? throw new GagalOrganisasi('Peran itu tidak ditemukan. Mungkin sudah dihapus.');
        $n = [...$p['anggota'], ...array_map(static fn (string $x): string => "{$x} (undangan)", $p['undangan'])];
        if ($n !== []) {
            throw new GagalOrganisasi("Peran {$p['nama']} masih dipakai: " . implode(', ', array_slice($n, 0, 5)) . (count($n) > 5 ? ', dan ' . (count($n) - 5) . ' lainnya' : '') . '. Cabut dulu dari mereka.');
        }

        $this->transaksiDb(function () use ($o, $kode, $p): void {
            // Sisa pada anggota yang sudah dikeluarkan atau undangan yang sudah selesai tidak berarti lagi.
            $this->jalankan('DELETE FROM ' . $this->q($this->t->peran) . ' WHERE peran = ?', [$p['peran']]);
            $tabel = $this->q($this->t->peranBuatan);
            $this->jalankan('DELETE FROM ' . $this->q($this->t->peranIzin) . " WHERE peran_id IN (SELECT id FROM {$tabel} WHERE organisasi_id = ? AND kode = ?)", [$o->id, $kode]);
            $this->jalankan("DELETE FROM {$tabel} WHERE organisasi_id = ? AND kode = ?", [$o->id, $kode]);
        });
        $this->kelola->lupakanPeranBuatan($o->id);
        $this->kelola->catat($o->id, KelolaOrganisasi::PERAN_HAPUS, $pelakuId, null, $p['nama'], $ip);
    }

    /** @return array<string, array{anggota?: list<string>, undangan?: list<string>}> peran => nama pemegangnya */
    private function pemakai(Organisasi $o): array
    {
        $hasil = [];
        foreach ($this->baris(
            'SELECT p.peran, u.nama FROM ' . $this->q($this->t->peran) . ' p JOIN ' . $this->q($this->t->anggota) . ' a ON a.id = p.anggota_id'
            . ' JOIN ' . $this->q($this->t->user) . ' u ON u.id = a.user_id WHERE a.organisasi_id = ? AND a.aktif = 1 AND p.peran LIKE ? ORDER BY LOWER(u.nama)',
            [$o->id, DaftarIzin::BUATAN . '%'],
        ) as $b) {
            $hasil[(string) $b['peran']]['anggota'][] = (string) $b['nama'];
        }
        foreach ($this->baris(
            'SELECT x.peran_modul, u.nama FROM ' . $this->q($this->t->undangan) . ' x JOIN ' . $this->q($this->t->user) . ' u ON u.id = x.user_id'
            . ' WHERE x.organisasi_id = ? AND x.status = ? AND x.kedaluwarsa_pada >= ? AND x.peran_modul IS NOT NULL ORDER BY LOWER(u.nama)',
            [$o->id, KelolaUndangan::MENUNGGU, $this->kelola->kini()->format('Y-m-d H:i:s')],
        ) as $b) {
            foreach ((array) json_decode((string) $b['peran_modul'], true) as $p) {
                if (is_string($p) && str_starts_with($p, DaftarIzin::BUATAN)) {
                    $hasil[$p]['undangan'][] = (string) $b['nama'];
                }
            }
        }

        return $hasil;
    }

    private function wajibTersedia(): void
    {
        if (! $this->tersedia()) {
            throw new GagalOrganisasi(self::PESAN_PERLU_PASANG);
        }
    }
}
