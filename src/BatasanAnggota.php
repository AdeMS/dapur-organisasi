<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi;

/**
 * Batasan tambahan dari sebuah modul atas anggota organisasi, di luar izin: izin menentukan APA yang boleh dilakukan,
 * batasan menentukan TERHADAP DATA MANA (mis. di Kabel: anggota hanya melihat aset di region tertentu). Halaman "Siapa
 * boleh apa" menampilkannya di samping izin, supaya gambaran akses seorang anggota lengkap di satu tempat.
 *
 * Modul menyebut kelasnya di 'organisasi' => ['batasan' => ['<modul>' => ['label' => 'Kabel', 'kelas' => Kelas::class]]].
 * Kelas itu diambil dari container. dapur-organisasi hanya menampilkan kalimatnya; aturan dan pengaturannya milik modul.
 */
interface BatasanAnggota
{
    /**
     * Anggota organisasi ini yang dibatasi, dengan keterangannya dalam satu kalimat pendek tanpa HTML,
     * mis. "Hanya aset di region Bandung dan Cimahi". Anggota yang tidak dibatasi tidak disebut. Admin Organisasi
     * tidak ditampilkan batasannya, walau disebut di sini.
     *
     * @return array<int, string> nomor akun => keterangan
     */
    public function untukOrganisasi(Organisasi $organisasi): array;
}
