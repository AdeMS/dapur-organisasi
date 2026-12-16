<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaHubungan;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\PetaAkses;
use AdeMS\Dapur\Organisasi\Tampil;
use AdeMS\Dapur\Organisasi\Wewenang;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Hubungan satu organisasi dengan organisasi lain (/organisasi/<kode>/hubungan): akses yang diberikan dan yang diterima.
 * Untuk Admin Organisasi, admin website, dan pemegang izin organisasi.hubungan.kelola.
 *
 * - GET: daftar; ?beri=<modul> form akses baru; ?ubah=<kode> form ubah; ?orang=<kode> memilih pemakai akses yang diterima;
 * - POST aksi=tinjau: memeriksa isian lalu menampilkan ringkasannya (nama lengkap penerima dan jumlah data yang akan
 *   terbuka) tanpa menyimpan; aksi=isi: kembali ke form; aksi=simpan: menyimpan;
 * - POST aksi=tangguhkan|lanjutkan|cabut|ulang (pemberi), aksi=terima|tolak|orang (penerima).
 */
final class HubunganHandler extends HandlerOrganisasi
{
    public const TEMPLATE        = 'organisasi::hubungan';
    public const TEMPLATE_FORM   = 'organisasi::hubungan-form';
    public const TEMPLATE_TINJAU = 'organisasi::hubungan-tinjau';
    public const TEMPLATE_ORANG  = 'organisasi::hubungan-orang';

    public function __construct(
        KelolaOrganisasi $kelola,
        Izin $izin,
        OrganisasiAktif $aktif,
        PenyajiHalaman $penyaji,
        string $lingkup,
        string $alamat,
        DateTimeZone $zona,
        DaftarUser $daftarUser,
        KelolaUndangan $undangan,
        private readonly KelolaHubungan $hubungan,
    ) {
        parent::__construct($kelola, $izin, $aktif, $penyaji, $lingkup, $alamat, $zona, $daftarUser, $undangan);
    }

    protected function tampil(ServerRequestInterface $request, User $user, Sesi $sesi, array $pesan): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o) || ! $this->hubungan->dipakai()) {
            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamat], 404);
        }
        $w = $this->wewenang($request, $user, $o);
        if (! $w->hubungan()) {
            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamat], 403);
        }

        $q = $request->getQueryParams();
        if ($this->hubungan->tersedia()) {
            if (is_string($q['beri'] ?? null) && isset($this->hubungan->daftar->modul[$q['beri']])) {
                return $this->form($request, $o, $q['beri'], null, []);
            }
            foreach (['ubah' => 'pemberi', 'orang' => 'penerima'] as $apa => $pihak) {
                if (! is_string($q[$apa] ?? null)) {
                    continue;
                }
                $h = $this->hubungan->satu($q[$apa]);
                if ($h === null || $h[$pihak]->id !== $o->id) {
                    return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamatHubungan($o)], 404);
                }

                return $apa === 'ubah' ? $this->form($request, $o, $h['modul'], $h, []) : $this->orang($request, $o, $h, $w, $pesan);
            }
        }

        $diterima = array_map($this->tampilHubungan(...), $this->hubungan->diterima($o));

        return $this->penyaji->halaman(self::TEMPLATE, $request, $pesan + $this->dasar($o) + [
            'diberikan'   => array_map($this->tampilHubungan(...), $this->hubungan->diberikan($o)),
            'menunggu'    => array_values(array_filter($diterima, static fn (array $h): bool => $h['status'] === KelolaHubungan::MENUNGGU)),
            'diterima'    => array_values(array_filter($diterima, static fn (array $h): bool => $h['status'] !== KelolaHubungan::MENUNGGU)),
            'tersedia'    => $this->hubungan->tersedia(),
            'pesanPasang' => KelolaHubungan::PESAN_PERLU_PASANG,
        ]);
    }

    protected function kirim(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o) || ! $this->hubungan->dipakai()) {
            return new EmptyResponse(404);
        }
        $w = $this->wewenang($request, $user, $o);
        if (! $w->hubungan()) {
            return new EmptyResponse(403);
        }

        $kode = self::teks($isi, 'kode');
        $aksi = self::teks($isi, 'aksi');
        $ip   = self::ip($request);
        $web  = $this->sebagaiWebsite($user, $o);
        if (in_array($aksi, ['tinjau', 'isi', 'simpan'], true)) {
            return $this->simpan($request, $user, $sesi, $o, $aksi, $kode, $isi, $web);
        }

        $alamat = $this->alamatHubungan($o);
        try {
            switch ($aksi) {
                case 'tangguhkan':
                    $this->hubungan->tangguhkan($o, $kode, $user->id, $ip, $web);

                    return $this->alihkan($sesi, $alamat, 'Akses ditangguhkan. Datanya langsung tertutup; pengaturannya tetap tersimpan.');
                case 'lanjutkan':
                    $this->hubungan->lanjutkan($o, $kode, $user->id, $ip, $web);

                    return $this->alihkan($sesi, $alamat, 'Akses dilanjutkan.');
                case 'cabut':
                    $this->hubungan->cabut($o, $kode, $user->id, $ip, $web);

                    return $this->alihkan($sesi, $alamat, 'Akses dicabut.');
                case 'ulang':
                    $this->hubungan->kirimUlang($o, $kode, $user->id, $ip, $web);

                    return $this->alihkan($sesi, $alamat, 'Akses ditawarkan lagi.');
                case 'terima':
                    $this->hubungan->terima($o, $kode, $user->id, $ip, $web);

                    return $this->alihkan($sesi, $alamat . '?orang=' . rawurlencode($kode), 'Akses diterima. Sekarang hanya Admin Organisasi yang bisa memakainya; pilih orang lain yang juga boleh.');
                case 'tolak':
                    $this->hubungan->tolak($o, $kode, $user->id, $ip, $web);

                    return $this->alihkan($sesi, $alamat, 'Akses ditolak.');
                case 'orang':
                    $this->aturOrang($o, $kode, $isi, $user, $ip, $web, $w);

                    return $this->alihkan($sesi, $alamat, 'Pemakai akses disimpan.');
                default:
                    return new EmptyResponse(400);
            }
        } catch (GagalOrganisasi $e) {
            return $this->alihkan($sesi, $alamat, null, $e->getMessage());
        }
    }

    /** @param array<mixed> $isi */
    private function simpan(ServerRequestInterface $request, User $user, Sesi $sesi, Organisasi $o, string $aksi, string $kode, array $isi, bool $web): ResponseInterface
    {
        $h = $kode === '' ? null : $this->hubungan->satu($kode);
        if ($kode !== '' && ($h === null || $h['pemberi']->id !== $o->id)) {
            return new EmptyResponse(404);
        }
        $modul = $h['modul'] ?? self::teks($isi, 'modul');
        if (! isset($this->hubungan->daftar->modul[$modul]) || ! $this->hubungan->tersedia()) {
            return new EmptyResponse(400);
        }
        if ($aksi === 'isi') {
            return $this->form($request, $o, $modul, $h, $isi);
        }

        try {
            $penerima = $h['penerima'] ?? $this->hubungan->cariPenerima($o, self::teks($isi, 'penerima'));
            if ($h === null) {
                $this->hubungan->periksaBaru($o, $penerima, $modul);
            }
            $jenis   = $h['jenis'] ?? self::teks($isi, 'jenis');
            $tingkat = self::teks($isi, 'tingkat');
            $boleh   = $this->hubungan->daftar->modul[$modul]['jenis'][$jenis]['tingkat'] ?? [];
            // Jenis yang hanya punya satu tingkat tidak menampilkan pilihannya.
            $tingkat = count($boleh) === 1 ? $boleh[0] : $tingkat;
            $this->hubungan->daftar->periksa($modul, $jenis, $tingkat);

            $berakhir = self::teks($isi, 'berakhir');
            $tanpa    = ($isi['tanpa_batas'] ?? '') === '1';
            if ($berakhir === '' && ! $tanpa) {
                throw new GagalOrganisasi('Pilih sampai kapan akses berlaku, atau centang "Tanpa batas waktu".');
            }
            $berakhir = $tanpa ? null : ($berakhir === ($h['berakhir'] ?? '') ? $berakhir : $this->kelola->periksaTanggal($berakhir));
            $cakupan  = $this->hubungan->cakupan($modul);
            $isiCakup = is_array($isi['cakupan'] ?? null) ? $isi['cakupan'] : [];
            $sah      = $cakupan->periksa($o, $isiCakup);

            if ($aksi === 'simpan') {
                $ip = self::ip($request);
                if ($h === null) {
                    $this->hubungan->beri($o, $penerima, $modul, $jenis, $tingkat, $sah, $berakhir, self::teks($isi, 'catatan'), $user->id, $ip, $web);
                    $pesan = "Akses ditawarkan kepada {$penerima->nama}. Datanya baru terbuka sesudah mereka menerimanya.";
                } else {
                    $this->hubungan->ubah($o, $kode, $tingkat, $sah, $berakhir, self::teks($isi, 'catatan'), $user->id, $ip, $web);
                    $pesan = 'Akses diubah' . ($h['status'] === KelolaHubungan::MENUNGGU ? '.' : ' dan langsung berlaku.');
                }

                return $this->alihkan($sesi, $this->alamatHubungan($o), $pesan);
            }

            $m = $this->hubungan->daftar->modul[$modul];

            return $this->penyaji->halaman(self::TEMPLATE_TINJAU, $request, $this->dasar($o) + [
                'hubungan'  => $h,
                'penerima'  => $penerima,
                'modul'     => $m,
                'jenis'     => $m['jenis'][$jenis],
                'tingkat'   => $m['tingkat'][$tingkat],
                'berakhir'  => $berakhir === null ? null : Tampil::tanggal($berakhir) . ' (' . Tampil::jarak($berakhir, $this->kelola->hariIni()) . ')',
                'catatan'   => self::teks($isi, 'catatan'),
                'cakupan'   => $cakupan->tinjau($o, $sah),
                'isian'     => self::ratakan([
                    'kode' => $kode, 'modul' => $modul, 'penerima' => $penerima->nama, 'jenis' => $jenis, 'tingkat' => $tingkat,
                    'berakhir' => $berakhir ?? '', 'tanpa_batas' => $tanpa ? '1' : '', 'catatan' => self::teks($isi, 'catatan'), 'cakupan' => $isiCakup,
                ]),
                'hariJawab' => KelolaHubungan::HARI_JAWAB,
            ]);
        } catch (GagalOrganisasi $e) {
            return $this->form($request, $o, $modul, $h, $isi, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed>|null $h   hubungan yang diubah, atau null untuk akses baru
     * @param array<mixed>              $isi isian terakhir bila form ditampilkan lagi
     */
    private function form(ServerRequestInterface $request, Organisasi $o, string $modul, ?array $h, array $isi, ?string $galat = null): ResponseInterface
    {
        $m    = $this->hubungan->daftar->modul[$modul];
        $ambil = static fn (string $kunci, string $bawaan): string => $isi === [] ? $bawaan : self::teks($isi, $kunci);
        $jenis = $h['jenis'] ?? $ambil('jenis', (string) array_key_first($m['jenis']));

        return $this->penyaji->halaman(self::TEMPLATE_FORM, $request, $this->dasar($o) + [
            'galat'     => $galat,
            'hubungan'  => $h,
            'namaModul' => $modul,
            'modul'     => $m,
            'form'      => [
                'penerima'    => $h['penerima']->nama ?? $ambil('penerima', ''),
                'jenis'       => isset($m['jenis'][$jenis]) ? $jenis : (string) array_key_first($m['jenis']),
                'tingkat'     => $ambil('tingkat', $h['tingkat'] ?? ''),
                'berakhir'    => $ambil('berakhir', $h['berakhir'] ?? ''),
                'tanpa_batas' => $isi === [] ? $h !== null && $h['berakhir'] === null : ($isi['tanpa_batas'] ?? '') === '1',
                'catatan'     => $ambil('catatan', $h['catatan'] ?? ''),
            ],
            'cakupan'   => $this->hubungan->cakupan($modul)->isian($o, $h['id'] ?? null, $isi === [] ? null : (is_array($isi['cakupan'] ?? null) ? $isi['cakupan'] : [])),
            'hariIni'   => $this->kelola->hariIni(),
        ], $galat === null ? 200 : 422);
    }

    /**
     * @param array<string, mixed> $h
     * @param array{pesan: ?string, galat: ?string} $pesan
     */
    private function orang(ServerRequestInterface $request, Organisasi $o, array $h, Wewenang $w, array $pesan): ResponseInterface
    {
        $pilih  = $this->hubungan->pemakai($h['id']);
        $daftar = $this->kelola->daftarIzin($o->id);
        $izin   = $this->hubungan->daftar->modul[$h['modul']]['izin'] ?? '';

        return $this->penyaji->halaman(self::TEMPLATE_ORANG, $request, $pesan + $this->dasar($o) + [
            'hubungan'  => $this->tampilHubungan($h),
            'anggota'   => array_map(static fn (array $a): array => [
                'kode'      => $a['kode'],
                'nama'      => $a['nama'],
                'email'     => $a['email'],
                'admin'     => $a['peran'] === KelolaOrganisasi::PERAN_ADMIN,
                'berlaku'   => $a['berlaku'],
                'dipilih'   => in_array($a['user_id'], $pilih, true),
                'punyaIzin' => ! $a['berlaku'] || isset($a['izin'][$izin]),
                'terkunci'  => ! $w->bolehPilihPemakai($a['user_id']),
            ], PetaAkses::susun($daftar, $this->kelola->anggota($o->id))),
            'labelIzin' => $daftar->labelIzin[$izin] ?? $izin,
        ]);
    }

    /** @param array<mixed> $isi */
    private function aturOrang(Organisasi $o, string $kode, array $isi, User $user, string $ip, bool $web, Wewenang $w): void
    {
        $h = $this->hubungan->satu($kode);
        if ($h === null || $h['penerima']->id !== $o->id) {
            throw new GagalOrganisasi('Akses ini tidak ditemukan.');
        }
        $minta = array_filter(is_array($isi['orang'] ?? null) ? $isi['orang'] : [], 'is_string');
        $lama  = $this->hubungan->pemakai($h['id']);
        $baru  = [];
        foreach ($this->kelola->anggota($o->id) as $a) {
            // Yang tidak boleh ia atur (dirinya sendiri, bila bukan Admin Organisasi) dibiarkan apa adanya.
            $dipilih = $w->bolehPilihPemakai($a['user_id']) ? $a['kode'] !== null && in_array($a['kode'], $minta, true) : in_array($a['user_id'], $lama, true);
            if ($dipilih && $a['peran'] !== KelolaOrganisasi::PERAN_ADMIN) {
                $baru[] = $a['user_id'];
            }
        }
        $this->hubungan->aturPemakai($o, $kode, $baru, $user->id, $ip, $web);
    }

    /** Bertindak sebagai Admin Website, bukan karena kedudukannya di organisasi ini. */
    private function sebagaiWebsite(User $user, Organisasi $o): bool
    {
        return ! $this->izin->adalahAdmin($user->id, $o) && ! $this->izin->boleh($user->id, $o, Wewenang::HUBUNGAN_KELOLA);
    }

    /** @return array<string, mixed> */
    private function dasar(Organisasi $o): array
    {
        return [
            'organisasi'     => $o,
            'alamat'         => $this->alamat,
            'alamatDetail'   => $this->alamatDetail($o),
            'alamatHubungan' => $this->alamatHubungan($o),
            'daftarModul'    => $this->hubungan->daftar->modul,
        ];
    }

    /**
     * @param array<string, mixed> $h hasil KelolaHubungan
     * @return array<string, mixed>
     */
    private function tampilHubungan(array $h): array
    {
        $kini = $this->kelola->hariIni();
        $d    = $this->hubungan->daftar;

        return $h + [
            'labelJenis'     => $d->labelJenis($h['modul'], $h['jenis']),
            'ikon'           => $d->modul[$h['modul']]['jenis'][$h['jenis']]['ikon'] ?? 'link-45deg',
            'labelTingkat'   => $d->labelTingkat($h['modul'], $h['tingkat']),
            'uraianTingkat'  => $d->modul[$h['modul']]['tingkat'][$h['tingkat']]['keterangan'] ?? '',
            'labelModul'     => $d->modul[$h['modul']]['label'] ?? $h['modul'],
            'labelStatus'    => KelolaHubungan::LABEL_STATUS[$h['status']],
            'berakhirTampil' => $h['berakhir'] !== null ? Tampil::tanggal($h['berakhir']) . ' (' . Tampil::jarak($h['berakhir'], $kini) . ')' : null,
            'batasTampil'    => Tampil::tanggal(Tampil::hari($h['kedaluwarsa_pada'], $this->zona)),
            'dipakaiTampil'  => $h['terakhir_dipakai'] !== null ? Tampil::tanggal(Tampil::hari($h['terakhir_dipakai'], $this->zona)) : null,
        ];
    }

    /**
     * Isian bersarang menjadi daftar nama => nilai untuk <input type="hidden">.
     *
     * @param array<mixed> $isi
     * @return list<array{0: string, 1: string}>
     */
    private static function ratakan(array $isi, string $awalan = ''): array
    {
        $hasil = [];
        foreach ($isi as $kunci => $nilai) {
            $nama = $awalan === '' ? (string) $kunci : "{$awalan}[{$kunci}]";
            if (is_array($nilai)) {
                $hasil = [...$hasil, ...self::ratakan($nilai, $nama)];
            } elseif (is_scalar($nilai)) {
                $hasil[] = [$nama, (string) $nilai];
            }
        }

        return $hasil;
    }
}
