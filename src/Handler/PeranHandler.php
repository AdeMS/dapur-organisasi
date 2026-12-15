<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Organisasi\DaftarIzin;
use AdeMS\Dapur\Organisasi\GagalOrganisasi;
use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaPeran;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Peran sebuah organisasi: peran bawaan modul (hanya dilihat dan disalin) dan peran buatan (disusun di sini). Hanya untuk
 * pengelola organisasi.
 *
 * - GET: daftar peran; ?baru=1 form peran baru, ?baru=1&dari=<peran> diisi dari peran lain, ?ubah=<kode> form ubah;
 * - POST aksi=simpan (kode kosong = baru; nama, keterangan, izin[]) dan aksi=hapus (kode).
 */
final class PeranHandler extends HandlerOrganisasi
{
    public const TEMPLATE = 'organisasi::peran';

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
        private readonly KelolaPeran $peran,
    ) {
        parent::__construct($kelola, $izin, $aktif, $penyaji, $lingkup, $alamat, $zona, $daftarUser, $undangan);
    }

    protected function tampil(ServerRequestInterface $request, User $user, Sesi $sesi, array $pesan, ?array $form = null, int $status = 200): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o) || ! $this->bolehKelola($request, $user, $o)) {
            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamat], 404);
        }

        $semua  = $this->kelola->daftarIzin();
        $buatan = $this->peran->daftar($o);
        $q      = $request->getQueryParams();
        if ($form === null && $this->peran->tersedia()) {
            if (is_string($q['ubah'] ?? null)) {
                $form = $this->peran->satu($o, $q['ubah']);
                if ($form === null) {
                    return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamatPeran($o)], 404);
                }
            } elseif (($q['baru'] ?? null) === '1') {
                $asal = is_string($q['dari'] ?? null) ? ($this->kelola->daftarIzin($o->id)->peran[$q['dari']] ?? null) : null;
                $form = [
                    'kode'       => '',
                    'nama'       => $asal === null ? '' : $asal['label'] . ' (salinan)',
                    'keterangan' => $asal['keterangan'] ?? '',
                    'izin'       => $asal['izin'] ?? [],
                ];
            }
        }

        $bawaan = array_filter($semua->peranPerModul(), static fn (string $m): bool => $m !== DaftarIzin::MODUL_BUATAN, ARRAY_FILTER_USE_KEY);

        return $this->penyaji->halaman(self::TEMPLATE, $request, $pesan + [
            'organisasi'   => $o,
            'bawaan'       => $bawaan,
            'buatan'       => $buatan,
            'modul'        => $semua->izinPerModul(),
            'labelIzin'    => $semua->labelIzin,
            'butuh'        => $semua->butuh,
            'form'         => $form === null ? null : $form + ['izin_baru' => [], 'anggota' => [], 'undangan' => []],
            'tersedia'     => $this->peran->tersedia(),
            'pesanPasang'  => KelolaPeran::PESAN_PERLU_PASANG,
            'alamatDetail' => $this->alamatDetail($o),
            'alamatPeran'  => $this->alamatPeran($o),
        ], $status);
    }

    protected function kirim(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o)) {
            return new EmptyResponse(404);
        }
        if (! $this->bolehKelola($request, $user, $o)) {
            return new EmptyResponse(403);
        }

        $kode = self::teks($isi, 'kode');
        $izin = is_array($isi['izin'] ?? null) ? array_values(array_filter($isi['izin'], 'is_string')) : [];
        try {
            switch ($isi['aksi'] ?? null) {
                case 'simpan':
                    $this->peran->simpan($o, $kode === '' ? null : $kode, self::teks($isi, 'nama'), self::teks($isi, 'keterangan'), $izin, $user->id, self::ip($request));

                    return $this->alihkan($sesi, $this->alamatPeran($o), 'Peran ' . self::teks($isi, 'nama') . ($kode === '' ? ' dibuat. Berikan kepada anggota lewat Atur peran modul di halaman organisasi.' : ' disimpan dan langsung berlaku.'));

                case 'hapus':
                    $this->peran->hapus($o, $kode, $user->id, self::ip($request));

                    return $this->alihkan($sesi, $this->alamatPeran($o), 'Peran dihapus.');

                default:
                    return new EmptyResponse(400);
            }
        } catch (GagalOrganisasi $e) {
            if (($isi['aksi'] ?? null) !== 'simpan') {
                return $this->alihkan($sesi, $this->alamatPeran($o), null, $e->getMessage());
            }

            // Form ditampilkan lagi dengan isian terakhir.
            $lama = $kode === '' ? null : $this->peran->satu($o, $kode);

            return $this->tampil($request, $user, $sesi, ['pesan' => null, 'galat' => $e->getMessage()], [
                'kode'       => $lama === null ? '' : $kode,
                'nama'       => self::teks($isi, 'nama'),
                'keterangan' => self::teks($isi, 'keterangan'),
                'izin'       => $izin,
            ] + ($lama ?? []), 422);
        }
    }
}
