<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Notifikasi;

use AdeMS\Dapur\Dashboard\Beranda\Pemberitahuan;
use AdeMS\Dapur\Dashboard\Notifikasi\Notifikasi;
use AdeMS\Dapur\Dashboard\Notifikasi\SumberNotifikasi;
use AdeMS\Dapur\Organisasi\KelolaHubungan;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\Tampil;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Notifikasi lonceng dari organisasi:
 *
 * - undangan yang menunggu jawaban user ini, dengan tombol Terima dan Tolak (tetap ada sampai dijawab);
 * - jawaban atas undangan yang ia kirim, selama seminggu;
 * - untuk Admin Organisasi, selama seminggu: anggota yang keluar sendiri, dan Admin Website yang bergabung sendiri;
 * - keanggotaan atau peran modul yang berakhir dalam seminggu: miliknya sendiri, dan milik anggota lain di organisasi
 *   tempat ia menjadi admin;
 * - untuk Admin Organisasi, akses antar organisasi: tawaran yang menunggu jawaban, jawaban atas tawarannya, akses yang
 *   ditutup pemberinya, yang segera berakhir, dan yang diatur Admin Website.
 */
final class SumberOrganisasi implements SumberNotifikasi
{
    public const HARI_PENGINGAT = 7;

    public function __construct(
        private readonly KelolaOrganisasi $kelola,
        private readonly KelolaUndangan $undangan,
        private readonly string $lingkup,
        /** Alamat halaman daftar organisasi. */
        private readonly string $alamat,
        private readonly DateTimeZone $zona,
        private readonly ?KelolaHubungan $hubungan = null,
    ) {
    }

    public function daftar(ServerRequestInterface $request, int $maks): array
    {
        $user = $request->getAttribute(User::class);
        if (! $user instanceof User) {
            return [];
        }
        try {
            if (! $this->kelola->tersedia() || ! $this->kelola->lengkap()) {
                return [];
            }
            $izin  = $this->kelola->daftarIzin();
            $label = static fn (string $peran): string => strtolower(KelolaOrganisasi::LABEL_PERAN[$peran] ?? $peran);
            $hasil = [];

            foreach ($this->undangan->untukUser($user->id, $this->lingkup) as $u) {
                $nama    = $u['organisasi']->nama;
                $hasil[] = new Notifikasi(
                    kunci: 'undangan:' . $u['kode'],
                    judul: "Undangan bergabung ke {$nama}",
                    keterangan: implode(' · ', array_filter([
                        $u['pengundang'] !== null ? "Dari {$u['pengundang']}" : '',
                        'sebagai ' . $label($u['peran']),
                        $u['berakhir'] !== null ? 'berlaku sampai ' . Tampil::tanggal($u['berakhir']) : '',
                        'jawab sebelum ' . Tampil::tanggal(Tampil::hari($u['kedaluwarsa_pada'], $this->zona)),
                    ])),
                    waktu: $u['dibuat_pada'],
                    waktuTeks: Tampil::waktu($u['dibuat_pada'], $this->zona),
                    tautan: $this->alamat,
                    ikon: 'envelope-paper',
                    aksi: [
                        ['label' => 'Terima', 'tautan' => $this->alamat, 'metode' => 'post', 'isi' => ['aksi' => 'undangan_terima', 'undangan' => $u['kode']], 'ikon' => 'check-lg', 'utama' => true],
                        [
                            'label' => 'Tolak', 'tautan' => $this->alamat, 'metode' => 'post', 'isi' => ['aksi' => 'undangan_tolak', 'undangan' => $u['kode']], 'ikon' => 'x-lg',
                            'konfirmasi' => 'Tolak undangan bergabung ke <b>' . htmlspecialchars($nama, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</b>?',
                        ],
                    ],
                    tugas: true,
                );
            }

            foreach ($this->undangan->hasilUntukPengundang($user->id, $this->lingkup, self::HARI_PENGINGAT) as $u) {
                $terima  = $u['status'] === KelolaUndangan::DITERIMA;
                $waktu   = (string) $u['diputuskan_pada'];
                $hasil[] = new Notifikasi(
                    kunci: 'hasil:' . $u['kode'],
                    judul: $u['nama'] . ($terima ? ' menerima' : ' menolak') . " undangan ke {$u['organisasi']->nama}",
                    keterangan: $terima ? 'Sekarang menjadi ' . $label($u['peran']) . '.' : 'Undangan tidak diterima.',
                    waktu: $waktu,
                    waktuTeks: Tampil::waktu($waktu, $this->zona),
                    tautan: $this->alamat . '/' . rawurlencode($u['organisasi']->kode),
                    tingkat: $terima ? Pemberitahuan::SUKSES : Pemberitahuan::PERINGATAN,
                    ikon: $terima ? 'person-check' : 'person-x',
                );
            }

            foreach ($this->kelola->kabarAdmin($user->id, $this->lingkup, self::HARI_PENGINGAT) as $b) {
                if ($b['peristiwa'] === KelolaOrganisasi::HUB_WEBSITE) {
                    $hasil[] = new Notifikasi(
                        kunci: 'peristiwa:' . $b['id'],
                        judul: "Admin Website {$b['pelaku']} mengatur akses antar organisasi di {$b['organisasi']}",
                        keterangan: $b['keterangan'],
                        waktu: $b['waktu'],
                        waktuTeks: Tampil::waktu($b['waktu'], $this->zona),
                        tautan: $this->alamatHubungan($b['organisasi_kode']),
                        tingkat: Pemberitahuan::PERINGATAN,
                        ikon: 'shield-exclamation',
                    );
                    continue;
                }
                $keluar  = $b['peristiwa'] === KelolaOrganisasi::KELUAR_SENDIRI;
                $hasil[] = new Notifikasi(
                    kunci: 'peristiwa:' . $b['id'],
                    judul: $keluar ? "{$b['user']} keluar dari {$b['organisasi']}" : "Admin Website {$b['user']} bergabung ke {$b['organisasi']}",
                    keterangan: $keluar ? 'Ia keluar atas kemauannya sendiri; semua perannya dicabut.' : 'Ia memasukkan dirinya sendiri sebagai anggota. Periksa riwayat bila ini tidak Anda ketahui.',
                    waktu: $b['waktu'],
                    waktuTeks: Tampil::waktu($b['waktu'], $this->zona),
                    tautan: $this->alamat . '/' . rawurlencode($b['organisasi_kode']),
                    tingkat: $keluar ? Pemberitahuan::INFO : Pemberitahuan::PERINGATAN,
                    ikon: $keluar ? 'box-arrow-right' : 'shield-exclamation',
                );
            }

            foreach ($this->hubungan?->kabar($user->id, $this->lingkup, self::HARI_PENGINGAT) ?? [] as $k) {
                $hasil[] = $this->kabarHubungan($k);
            }

            $kini = $this->kelola->hariIni();
            foreach ($this->kelola->akanBerakhir($user->id, $this->lingkup, self::HARI_PENGINGAT) as $b) {
                $siapa  = $b['saya'] ? 'Anda' : $b['user'];
                $apa    = $b['jenis'] === 'peran' ? 'Peran ' . $this->kelola->daftarIzin($b['organisasi_id'])->labelPeran((string) $b['peran']) . ' untuk ' . $siapa : 'Keanggotaan ' . $siapa;
                $sidik  = substr(sha1(implode('|', [$b['jenis'], $b['organisasi_kode'], $b['user_id'], (string) $b['peran'], $b['berakhir']])), 0, 24);
                $hasil[] = new Notifikasi(
                    kunci: 'berakhir:' . $sidik,
                    judul: "{$apa} di {$b['organisasi']} berakhir " . Tampil::jarak($b['berakhir'], $kini),
                    keterangan: 'Berlaku sampai ' . Tampil::tanggal($b['berakhir']) . ($b['saya'] ? '. Hubungi Admin Organisasi bila perlu diperpanjang.' : '. Perpanjang dari daftar anggota bila masih diperlukan.'),
                    waktu: $b['berakhir'],
                    waktuTeks: Tampil::tanggal($b['berakhir']),
                    tautan: $this->alamat . '/' . rawurlencode($b['organisasi_kode']),
                    tingkat: Pemberitahuan::PERINGATAN,
                    ikon: 'hourglass-split',
                );
            }

            return array_slice($hasil, 0, max(0, $maks));
        } catch (Throwable $e) {
            // Lonceng tidak boleh menjatuhkan halaman lain.
            error_log('dapur-organisasi: notifikasi gagal: ' . $e->getMessage());

            return [];
        }
    }

    private function alamatHubungan(string $kodeOrganisasi): string
    {
        return $this->alamat . '/' . rawurlencode($kodeOrganisasi) . '/hubungan';
    }

    /** @param array{apa: string, organisasi: \AdeMS\Dapur\Organisasi\Organisasi, hubungan: array<string, mixed>} $k hasil KelolaHubungan::kabar() */
    private function kabarHubungan(array $k): Notifikasi
    {
        $h      = $k['hubungan'];
        $saya   = $k['organisasi'];
        $lain   = $h['pemberi']->id === $saya->id ? $h['penerima'] : $h['pemberi'];
        $jenis  = $this->hubungan?->daftar->labelJenis($h['modul'], $h['jenis']) ?? '';
        $sampai = $h['berakhir'] !== null ? 'berlaku sampai ' . Tampil::tanggal($h['berakhir']) : 'tanpa batas waktu';
        $waktu  = $h['diputuskan_pada'] ?? $h['dibuat_pada'];
        $tutup  = $h['status'] === KelolaHubungan::DITANGGUHKAN ? 'ditangguhkan' : 'dicabut';
        $terima = $h['status'] === KelolaHubungan::AKTIF;
        [$judul, $keterangan, $tingkat, $ikon] = match ($k['apa']) {
            'tawaran'  => [
                "{$lain->nama} menawarkan akses ke datanya",
                "Untuk {$saya->namaPendek()} sebagai {$jenis} · {$sampai} · jawab sebelum " . Tampil::tanggal(Tampil::hari($h['kedaluwarsa_pada'], $this->zona)),
                Pemberitahuan::INFO, 'link-45deg',
            ],
            'dijawab'  => [
                $lain->nama . ($terima ? ' menerima akses' : ' menolak akses'),
                $terima ? "Sekarang bisa melihat data {$saya->namaPendek()} yang Anda buka · {$sampai}." : 'Tidak ada data yang terbuka.',
                $terima ? Pemberitahuan::SUKSES : Pemberitahuan::PERINGATAN, $terima ? 'check2-circle' : 'x-circle',
            ],
            'ditutup'  => ["Akses dari {$lain->nama} {$tutup}", 'Datanya tidak lagi terlihat di ' . $saya->namaPendek() . '.', Pemberitahuan::PERINGATAN, 'lock'],
            default    => [
                ($h['pemberi']->id === $saya->id ? "Akses untuk {$lain->nama}" : "Akses dari {$lain->nama}") . ' berakhir ' . Tampil::jarak((string) $h['berakhir'], $this->kelola->hariIni()),
                "{$jenis} · {$sampai}" . ($h['pemberi']->id === $saya->id ? '. Perpanjang bila masih diperlukan.' : ". Hubungi {$lain->namaPendek()} bila perlu diperpanjang."),
                Pemberitahuan::PERINGATAN, 'hourglass-split',
            ],
        };
        $waktu = $k['apa'] === 'berakhir' ? (string) $h['berakhir'] : $waktu;

        return new Notifikasi(
            // Status dan tanggal ikut di kunci, agar perubahan berikutnya menjadi kabar baru.
            kunci: 'hubungan:' . substr(sha1(implode('|', [$k['apa'], $h['kode'], $h['status'], $saya->kode, $waktu])), 0, 24),
            judul: $judul,
            keterangan: $keterangan,
            waktu: $waktu,
            waktuTeks: $k['apa'] === 'berakhir' ? Tampil::tanggal($waktu) : Tampil::waktu($waktu, $this->zona),
            tautan: $this->alamatHubungan($saya->kode),
            tingkat: $tingkat,
            ikon: $ikon,
            tugas: $k['apa'] === 'tawaran',
        );
    }
}
