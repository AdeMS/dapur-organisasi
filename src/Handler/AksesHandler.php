<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Handler;

use AdeMS\Dapur\Organisasi\Izin;
use AdeMS\Dapur\Organisasi\KelolaHubungan;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi;
use AdeMS\Dapur\Organisasi\KelolaUndangan;
use AdeMS\Dapur\Organisasi\Organisasi;
use AdeMS\Dapur\Organisasi\OrganisasiAktif;
use AdeMS\Dapur\Organisasi\PetaAkses;
use AdeMS\Dapur\Organisasi\Tampil;
use AdeMS\Dapur\User\DaftarUser;
use AdeMS\Dapur\User\PenyajiHalaman;
use AdeMS\Dapur\User\Sesi;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Diactoros\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * "Siapa boleh apa" (/organisasi/<kode>/akses): izin tiap anggota beserta asalnya. Untuk Admin Organisasi, admin
 * website, dan yang berizin melihat riwayat (Wewenang::RIWAYAT_LIHAT); halaman ini hanya membaca.
 *
 * Tiga tampilan:
 * - tabel anggota x izin untuk satu modul (?modul=<awalan>, bawaan modul pertama);
 * - satu anggota (?anggota=<kode akun>): status, peran, dan semua izinnya dengan asalnya;
 * - satu izin (?izin=<nama>): siapa saja yang memilikinya dan dari mana.
 */
final class AksesHandler extends HandlerOrganisasi
{
    public const TEMPLATE = 'organisasi::akses';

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
        private readonly ?KelolaHubungan $hubungan = null,
        /** @var array<string, array{label: string, sumber: \Closure(): \AdeMS\Dapur\Organisasi\BatasanAnggota}> batasan dari modul, lihat BatasanAnggota */
        private readonly array $batasan = [],
    ) {
        parent::__construct($kelola, $izin, $aktif, $penyaji, $lingkup, $alamat, $zona, $daftarUser, $undangan);
    }

    protected function tampil(ServerRequestInterface $request, User $user, Sesi $sesi, array $pesan): ResponseInterface
    {
        $o = $this->organisasi($request);
        if ($o === null || ! $this->bolehLihat($request, $user, $o)) {
            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamat], 404);
        }
        if (! $this->wewenang($request, $user, $o)->riwayat()) {
            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamat], 403);
        }

        $daftar  = $this->kelola->daftarIzin($o->id);
        $modul   = $daftar->izinPerModul();
        $kini    = $this->kelola->hariIni();
        $batasan = $this->batasan($o);
        $susunan = array_map(static fn (array $a): array => $a + [
            'berakhirTampil' => $a['berakhir'] !== null ? Tampil::tanggal($a['berakhir']) : null,
            'labelStatus'    => KelolaOrganisasi::LABEL_STATUS[$a['status']] ?? $a['status'],
            'jumlahIzin'     => count($a['izin']),
            // Admin Organisasi memiliki semua izin atas semua data, jadi batasan modul tidak berlaku baginya.
            'batasan'        => $a['peran'] === KelolaOrganisasi::PERAN_ADMIN ? [] : ($batasan[(int) $a['user_id']] ?? []),
        ], PetaAkses::susun($daftar, $this->kelola->anggota($o->id)));

        $q      = $request->getQueryParams();
        $pilih  = is_string($q['modul'] ?? null) && isset($modul[$q['modul']]) ? $q['modul'] : (array_key_first($modul) ?? '');
        $data   = [
            'organisasi'   => $o,
            'alamat'       => $this->alamat,
            'alamatDetail' => $this->alamatDetail($o),
            'alamatPeran'   => $this->alamatPeran($o),
            'alamatAkses'  => $this->alamatAkses($o),
            'modul'        => $modul,
            'pilihModul'   => $pilih,
            'susunan'      => $susunan,
            'pengelolaWebsite' => $this->pengelolaWebsite(),
            'jumlahIzin'   => count($daftar->izin),
            'labelIzin'    => $daftar->labelIzin,
            'labelPeran'   => KelolaOrganisasi::LABEL_PERAN,
            'tampilan'     => 'tabel',
            'organisasiLain' => $this->organisasiLain($o),
            'alamatHubungan' => $this->wewenang($request, $user, $o)->hubungan() ? $this->alamatHubungan($o) : null,
            'satuAnggota'  => null,
            'satuIzin'     => null,
        ];

        // Satu anggota: semua izinnya dengan asalnya, dan peran modulnya dengan masa berlakunya.
        if (is_string($q['anggota'] ?? null)) {
            foreach ($susunan as $a) {
                if ($a['kode'] !== null && hash_equals($a['kode'], $q['anggota'])) {
                    $izin = [];
                    foreach ($modul as $awalan => $m) {
                        foreach ($m['izin'] as $nama => $keterangan) {
                            $izin[$m['label']][] = [
                                'nama'       => $nama,
                                'keterangan' => $keterangan,
                                'punya'      => isset($a['izin'][$nama]),
                                'asal'       => isset($a['izin'][$nama]) ? PetaAkses::uraianAsal($daftar, $a['izin'][$nama]) : '',
                            ];
                        }
                    }

                    return $this->penyaji->halaman(self::TEMPLATE, $request, ['tampilan' => 'anggota', 'satuAnggota' => $a + [
                        'izinPerModul'  => $izin,
                        'berakhirJarak' => $a['berakhir'] !== null ? Tampil::jarak($a['berakhir'], $kini) : null,
                        'peranTampil'   => array_map(static fn (string $p, array $r): array => [
                            'label'    => $daftar->labelPeran($p),
                            'berakhir' => $r['berakhir'] !== null ? Tampil::tanggal($r['berakhir']) : null,
                            'berlaku'  => $r['berlaku'],
                            'terdaftar' => $daftar->adaPeran($p),
                        ], array_keys($a['peran_rinci']), $a['peran_rinci']),
                    ]] + $data);
                }
            }

            return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamatAkses($o)], 404);
        }

        // Satu izin: siapa saja yang memilikinya.
        if (is_string($q['izin'] ?? null)) {
            $nama = $q['izin'];
            if (! isset($daftar->izin[$nama])) {
                return $this->penyaji->halaman('organisasi::tidak-ada', $request, ['alamat' => $this->alamatAkses($o)], 404);
            }

            return $this->penyaji->halaman(self::TEMPLATE, $request, ['tampilan' => 'izin', 'satuIzin' => [
                'nama'       => $nama,
                'keterangan' => $daftar->izin[$nama],
                'modul'      => $modul[(string) strstr($nama, '.', true)]['label'] ?? '',
                'pemilik'    => array_map(
                    static fn (array $a): array => $a + ['asal' => PetaAkses::uraianAsal($daftar, $a['izin'][$nama])],
                    PetaAkses::pemilik($susunan, $nama),
                ),
            ]] + $data);
        }

        return $this->penyaji->halaman(self::TEMPLATE, $request, $data);
    }

    /**
     * Batasan dari modul per anggota (lihat BatasanAnggota). Modul yang gagal dibaca dilewati dan dicatat, supaya
     * halaman ini tetap tampil.
     *
     * @return array<int, list<array{modul: string, teks: string}>> nomor akun => batasannya
     */
    private function batasan(Organisasi $o): array
    {
        $hasil = [];
        foreach ($this->batasan as $nama => $b) {
            try {
                foreach (($b['sumber'])()->untukOrganisasi($o) as $userId => $teks) {
                    if (is_string($teks) && trim($teks) !== '') {
                        $hasil[(int) $userId][] = ['modul' => $b['label'], 'teks' => trim($teks)];
                    }
                }
            } catch (\Throwable $e) {
                error_log(sprintf('dapur-organisasi: batasan anggota dari "%s" dilewati: %s', $nama, $e->getMessage()));
            }
        }

        return $hasil;
    }

    /**
     * Organisasi lain yang sekarang bisa melihat data organisasi ini, atau null bila tidak ada modul yang memakainya.
     *
     * @return list<array<string, mixed>>|null
     */
    private function organisasiLain(Organisasi $o): ?array
    {
        if ($this->hubungan === null || ! $this->hubungan->dipakai() || ! $this->hubungan->tersedia()) {
            return null;
        }
        $d = $this->hubungan->daftar;

        return array_map(fn (array $h): array => [
            'nama'     => $h['penerima']->nama,
            'jenis'    => $d->labelJenis($h['modul'], $h['jenis']),
            'tingkat'  => $d->labelTingkat($h['modul'], $h['tingkat']),
            'cakupan'  => $h['cakupan'],
            'berakhir' => $h['berakhir'] !== null ? Tampil::tanggal($h['berakhir']) : null,
            'pemakai'  => $h['pemakai'],
            'dipakai'  => $h['terakhir_dipakai'] !== null ? Tampil::tanggal(Tampil::hari($h['terakhir_dipakai'], $this->zona)) : null,
        ], array_values(array_filter($this->hubungan->diberikan($o), static fn (array $h): bool => $h['berlaku'])));
    }

    protected function kirim(ServerRequestInterface $request, User $user, Sesi $sesi, array $isi): ResponseInterface
    {
        // Halaman ini hanya membaca.
        return new EmptyResponse(405);
    }
}
