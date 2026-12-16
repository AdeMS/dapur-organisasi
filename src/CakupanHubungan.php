<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

/**
 * Cakupan sebuah hubungan: bagian data mana yang dibuka. dapur-organisasi hanya mengenal siapa memberi akses ke siapa;
 * isinya (mis. jenis aset di Kabel) milik modul. Modul menyebut kelas yang menerapkan interface ini di
 * 'organisasi' => ['hubungan' => ['<modul>' => ['cakupan' => Kelas::class]]] (lihat DaftarHubungan).
 *
 * Hubungan yang belum punya cakupan harus dianggap TIDAK membuka apa pun.
 */
interface CakupanHubungan
{
    /**
     * Isian cakupan di form hubungan. Nama isian di templat harus berada di bawah 'cakupan', mis. name="cakupan[jenis][]".
     *
     * @param int|null     $hubunganId hubungan yang diubah, atau null untuk hubungan baru
     * @param array|null   $isi        isian terakhir (form ditampilkan lagi), atau null
     * @return array{templat: string, data: array<string, mixed>}
     */
    public function isian(Organisasi $pemberi, ?int $hubunganId, ?array $isi): array;

    /**
     * Memeriksa isian dan mengembalikan cakupan yang sah untuk tinjau() dan simpan().
     *
     * @param array<mixed> $isi
     * @return array<string, mixed>
     * @throws GagalOrganisasi
     */
    public function periksa(Organisasi $pemberi, array $isi): array;

    /**
     * Apa yang akan terbuka, ditampilkan sebelum disimpan.
     *
     * @param array<string, mixed> $cakupan hasil periksa()
     * @return array{ringkas: string, satuan: string, jumlah: list<array{label: string, n: int}>}
     */
    public function tinjau(Organisasi $pemberi, array $cakupan): array;

    /** Menyimpan cakupan; dipanggil di dalam transaksi yang sama dengan hubungannya. @param array<string, mixed> $cakupan */
    public function simpan(int $hubunganId, array $cakupan): void;

    /** Cakupan yang tersimpan dalam satu kalimat pendek, mis. "Semua jenis aset kecuali Pelanggan". */
    public function ringkasan(Organisasi $pemberi, int $hubunganId): string;
}
