# Organisasi Dapur AdeMS

Modul **organisasi** untuk [Dapur AdeMS](https://github.com/AdeMS/dapur): perusahaan atau organisasi, anggotanya,
organisasi yang sedang dipakai user, serta **izin dan peran per modul**.

Dengan modul ini, satu website bisa dipakai beberapa perusahaan sekaligus. Contohnya Kabel AdeMS: pemilik jaringan,
vendor maintenance, calon penyewa, dan dinas masing-masing punya organisasi sendiri, dan setiap anggota hanya bisa
melakukan apa yang diizinkan perannya.

## Kebutuhan

- PHP 8.2 sampai 8.5
- Dapur AdeMS dengan [adems/dapur-dashboard](https://github.com/AdeMS/dapur-dashboard) 2.16 atau lebih baru (ikut
  terpasang otomatis, bersama [adems/dapur-user](https://github.com/AdeMS/dapur-user) dan
  [adems/dapur-database](https://github.com/AdeMS/dapur-database))
- Database MySQL/MariaDB, PostgreSQL, atau SQLite

## Pemasangan

1. Tambahkan paket ke `composer.local.json` di folder inti Dapur, lalu jalankan `composer update`:

   ```json
   { "require": { "adems/dapur-organisasi": "^1.0" } }
   ```

2. Aktifkan modulnya **sesudah** dashboard. Untuk satu website, di `config/website.php` website itu:

   ```php
   'modul' => [
       AdeMS\Dapur\Dashboard\ConfigProvider::class,
       AdeMS\Dapur\Organisasi\ConfigProvider::class,
   ],
   ```

   Untuk dashboard utama (inti), tambahkan `AdeMS\Dapur\Organisasi\ConfigProvider::class` ke `config/modul.local.php`.

3. Buat tabelnya dari folder inti: `php dapur pasang` (atau `php dapur pasang --website=<domain>` untuk website).

4. Hapus cache konfigurasi: `composer clear-config-cache`.

Menu **Organisasi** muncul di kelompok Pengaturan dashboard.

## Konsep

### Organisasi milik satu website

Setiap organisasi terdaftar di satu website (kolom `lingkup`, sama dengan lingkup akses Dapur: domain website, atau
`dashboard` di inti). Organisasi di website lain tidak terlihat dan tidak bisa dibuka, walaupun kodenya diketahui.
Alamat organisasi memakai kode acak 22 huruf, bukan nomor urut, misalnya `/organisasi/4fJ8...`.

### Anggota dan peran dasar

Satu user boleh menjadi anggota **beberapa organisasi** (misalnya teknisi yang bekerja untuk dua vendor). Peran dasar
di dalam organisasi ada dua:

| Peran | Hak |
|---|---|
| Admin | Mengubah data organisasi, menambah/mengeluarkan anggota, mengatur peran; memiliki semua izin modul |
| Anggota | Hanya izin dari peran modul yang diberikan kepadanya |

Setiap organisasi selalu punya paling sedikit satu admin: admin terakhir tidak bisa dikeluarkan atau diturunkan.

Admin website (admin web dan admin super) boleh membuat organisasi, melihat dan mengelola semua organisasi di website
itu, serta menonaktifkan organisasi.

### Menambah anggota

Admin organisasi menambah anggota dengan email:

- **akun yang sudah ada** langsung menjadi anggota; bila akun itu belum punya akses ke website ini, akses sebagai
  anggota website diberikan sekalian (tercatat di riwayat akun dapur-user);
- **email yang belum terdaftar** dibuatkan akun dan dikirimi undangan untuk membuat kata sandi (berlaku 48 jam).
  Ini butuh pengiriman email aktif ([adems/dapur-email](https://github.com/AdeMS/dapur-email)); tanpa itu, admin website
  membuat akunnya lebih dulu di halaman User.

Batasan domain email website (`'user' => ['domain_email' => [...]]`) tetap berlaku.

### Organisasi aktif

User yang menjadi anggota beberapa organisasi memilih organisasi yang sedang dipakai (tombol **Pakai** di halaman
Organisasi). Pilihan disimpan di session. Bila organisasi itu dinonaktifkan atau user dikeluarkan, organisasi pertama
miliknya (urut nama) yang dipakai.

Modul lain membacanya lewat layanan `OrganisasiAktif`:

```php
$aktif = $container->get(AdeMS\Dapur\Organisasi\OrganisasiAktif::class)
    ->untuk($sesi, $user->id, AdeMS\Dapur\User\Konteks::lingkup());
// null bila user belum menjadi anggota organisasi mana pun
// ['organisasi' => Organisasi, 'peran' => 'admin'|'anggota']
```

## Izin dan peran modul

Setiap modul mendaftarkan **izin** (apa yang bisa dilakukan) dan **peran** (kumpulan izin) di ConfigProvider-nya.
Nama memakai awalan nama modul, huruf kecil, dipisah titik:

```php
'organisasi' => [
    'izin'  => [
        'kabel.aset.lihat'   => 'Melihat aset',
        'kabel.aset.ajukan'  => 'Mengajukan perubahan aset',
        'kabel.aset.setujui' => 'Menyetujui perubahan aset',
    ],
    'peran' => [
        'kabel.teknisi' => [
            'label'      => 'Teknisi',
            'modul'      => 'Kabel',
            'izin'       => ['kabel.aset.lihat', 'kabel.aset.ajukan'],
            'keterangan' => 'Melihat aset dan mengajukan perubahan',
        ],
    ],
],
```

Admin organisasi memberikan peran modul kepada anggota lewat **Atur peran modul…** di halaman organisasi. Database
hanya menyimpan nama peran yang diberikan; daftar izin tiap peran tetap di kode modul, jadi memperbaiki izin sebuah
peran cukup dengan memperbarui modulnya. Peran yang tidak lagi didaftarkan modul diabaikan.

Di dalam handler, periksa izin sebelum menampilkan atau mengubah data:

```php
$izin = $container->get(AdeMS\Dapur\Organisasi\Izin::class);
if (! $izin->boleh($user->id, $organisasi, 'kabel.aset.ajukan')) {
    return new Laminas\Diactoros\Response\EmptyResponse(403);
}
```

Izin hanya berlaku bila organisasinya aktif dan user masih anggota aktif.

> Konsep ini dikenal sebagai **RBAC** (*role-based access control*): hak diberikan lewat peran, bukan satu per satu
> kepada user. Lihat juga pola [ConfigProvider di Laminas](https://docs.laminas.dev/laminas-config-aggregator/) yang
> dipakai untuk menggabungkan daftar izin dari banyak modul.

## Tabel

Dibuat oleh `php dapur pasang` (awalan dari `'database' => ['awalan_tabel']`):

| Tabel | Isi |
|---|---|
| `organisasi` | kode, lingkup, nama, nama singkat, inisial, aktif |
| `organisasi_anggota` | organisasi, user, peran dasar, aktif (anggota yang dikeluarkan tetap disimpan, nonaktif) |
| `organisasi_peran` | peran modul tiap anggota |
| `organisasi_riwayat` | perubahan organisasi, anggota, dan peran: siapa, kapan, apa |

Akun yang dihapus otomatis keluar dari semua organisasinya.

## Lisensi

BSD-3-Clause. Lihat [LICENSE.md](LICENSE.md).
