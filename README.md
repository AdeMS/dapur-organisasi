# Organisasi Dapur AdeMS

Modul **organisasi** untuk [Dapur AdeMS](https://github.com/AdeMS/dapur): perusahaan atau organisasi, anggotanya,
organisasi yang sedang dipakai user, serta **izin dan peran per modul**.

Dengan modul ini, satu website bisa dipakai beberapa perusahaan sekaligus. Contohnya Kabel AdeMS: pemilik jaringan,
vendor maintenance, calon penyewa, dan dinas masing-masing punya organisasi sendiri, dan setiap anggota hanya bisa
melakukan apa yang diizinkan perannya.

Yang diurus modul ini:

- anggota masuk lewat **undangan** yang harus diterima dulu;
- organisasi menyusun **peran sendiri** dari izin yang disediakan modul, dan menu mengikuti izin tiap anggota;
- keanggotaan dan peran bisa diberi **masa berlaku**, dan anggota bisa **ditangguhkan** tanpa kehilangan perannya;
- halaman **Siapa boleh apa** menunjukkan hak tiap anggota dan dari mana hak itu didapat;
- undangan dan keanggotaan yang segera berakhir muncul di **lonceng** dashboard;
- mengurus anggota bisa diserahkan kepada **Staff Administrasi** tanpa memberinya kuasa penuh;
- sebuah organisasi bisa memberi **organisasi lain akses melihat** sebagian datanya, yang bisa dicabut kapan saja;
- **logo** dan nama organisasi yang sedang dipakai tampil di menu samping, dan bisa diganti di situ;
- semua perubahan tercatat di **riwayat** organisasi.

## Kebutuhan

- PHP 8.2 sampai 8.5
- Dapur AdeMS dengan [adems/dapur-dashboard](https://github.com/AdeMS/dapur-dashboard) 2.20 atau lebih baru (ikut
  terpasang otomatis, bersama [adems/dapur-user](https://github.com/AdeMS/dapur-user),
  [adems/dapur-email](https://github.com/AdeMS/dapur-email), dan
  [adems/dapur-database](https://github.com/AdeMS/dapur-database))
- Database MySQL/MariaDB, PostgreSQL, atau SQLite
- Untuk logo: ekstensi PHP `gd` dengan dukungan WebP, dan folder `data/upload/` yang bisa ditulis web server

## Pemasangan

1. Tambahkan paket ke `composer.local.json` di folder inti Dapur, lalu jalankan `composer update`:

   ```json
   { "require": { "adems/dapur-organisasi": "^1.5" } }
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
| Admin Organisasi (`admin`) | Mengubah data organisasi, mengundang/mengeluarkan anggota, mengatur peran; memiliki semua izin modul |
| Anggota | Hanya izin dari peran modul yang diberikan kepadanya |

Setiap organisasi selalu punya paling sedikit satu **admin tetap**: admin yang aktif, tidak ditangguhkan, dan tanpa
tanggal berakhir. Admin tetap terakhir tidak bisa dikeluarkan, diturunkan, ditangguhkan, atau diberi tanggal berakhir;
jadikan anggota lain admin lebih dulu.

Admin website (admin website dan admin super) boleh membuat organisasi, melihat dan mengelola semua organisasi di website
itu, serta menonaktifkan organisasi. Kuasanya berasal dari website, bukan dari keanggotaan, jadi mereka tidak selalu ada
di daftar anggota. Karena itu namanya ditulis di bawah daftar anggota dan di halaman Siapa boleh apa. Bila seorang admin
website memasukkan dirinya sendiri menjadi anggota, semua Admin Organisasi dikabari lewat lonceng.

### Mengurus organisasi tanpa kuasa penuh

Modul ini mendaftarkan empat izinnya sendiri, yang bisa dicentang di peran buatan:

| Izin | Boleh |
|---|---|
| `organisasi.anggota.kelola` | Mengundang, menangguhkan, dan mengeluarkan anggota, serta mengatur masa berlaku dan peran modulnya |
| `organisasi.riwayat.lihat` | Melihat riwayat dan Siapa boleh apa |
| `organisasi.data.ubah` | Mengubah nama, nama singkat, inisial, dan logo |
| `organisasi.hubungan.kelola` | Memberi organisasi lain akses melihat data, dan menjawab akses yang diterima |

Peran bawaan **Staff Administrasi** berisi dua izin pertama. Memberi akses ke luar sengaja tidak termasuk.

Supaya izin itu tidak bisa dipakai menaikkan hak, berlaku pengaman berikut (kelas `Wewenang`), juga lewat undangan:

1. Ia hanya bisa memberi atau mencabut peran yang **semua izinnya juga ia miliki**. Peran lain tampil dengan tanda gembok
   dan dibiarkan apa adanya. Jadi Staff Administrasi yang perlu memberikan peran Teknisi harus memegang peran yang
   berisi izin teknisi itu juga.
2. Ia tidak bisa mengubah **Admin Organisasi**, dan tidak bisa mengubah **keanggotaannya sendiri**.
3. Mengangkat atau menurunkan Admin Organisasi dan menyusun peran buatan tetap hanya oleh Admin Organisasi.

### Keluar dari organisasi

Setiap anggota bisa keluar sendiri lewat tombol di bawah halaman organisasi; Admin Organisasi dikabari lewat lonceng.
Admin tetap terakhir harus mengangkat penggantinya dulu. Untuk kembali, orang itu perlu diundang lagi.

### Logo

Logo diunggah di halaman organisasi (dipotong dan diperkecil di browser, lalu disimpan server sebagai WebP paling besar
512 piksel). Filenya disimpan di `data/upload/organisasi/` di folder inti, atau folder lain:

```php
'organisasi' => ['folder_logo' => '/path/ke/folder'],
```

Logo hanya bisa dibuka user yang sudah masuk. Organisasi tanpa logo ditandai dengan inisialnya.

### Mengundang anggota

Orang tidak langsung menjadi anggota. Admin Organisasi **mengundang** dengan email, sekaligus menentukan peran, peran
modul, dan (bila perlu) sampai kapan keanggotaannya berlaku. Orang yang diundang melihat undangannya di lonceng dan di
halaman Organisasi, lalu memilih **Terima** atau **Tolak**. Hak baru ada setelah undangan diterima.

- **Akun yang sudah ada** dikabari lewat lonceng, dan lewat email bila pengiriman email aktif
  ([adems/dapur-email](https://github.com/AdeMS/dapur-email)). Bila akun itu belum punya akses ke website ini, akses
  sebagai anggota website diberikan saat diundang agar ia bisa masuk dan menjawab (tercatat di riwayat akun dapur-user).
- **Email yang belum terdaftar** dibuatkan akun dan dikirimi tautan membuat kata sandi (berlaku 48 jam); sesudah masuk
  ia menjawab undangannya. Ini butuh pengiriman email aktif; tanpa itu, admin website membuat akunnya lebih dulu di
  halaman User.
- Undangan bisa dijawab selama **14 hari**, lalu kedaluwarsa sendiri. Admin bisa **membatalkan** undangan yang menunggu
  dan **mengirim ulang** undangan yang menunggu atau kedaluwarsa.
- Satu orang hanya punya satu undangan yang menunggu per organisasi.
- Pengundang dikabari di lonceng saat undangannya diterima atau ditolak.
- Admin website yang belum menjadi anggota cukup mengundang emailnya sendiri: ia langsung menjadi anggota.

Batasan domain email website (`'user' => ['domain_email' => [...]]`) tetap berlaku untuk akses baru. Akses ke website
tidak dicabut otomatis bila undangan ditolak atau anggota dikeluarkan; admin website mengaturnya di halaman User.

### Masa berlaku dan penangguhan

Keanggotaan dan tiap peran modul boleh diberi **tanggal berakhir**: hari terakhir berlaku, dihitung menurut zona waktu
website (`'user' => ['zona_waktu' => ...]`). Lewat tanggal itu haknya berhenti sendiri, tanpa ada yang perlu
dijalankan. Anggotanya tetap terdaftar dengan tanda **Berakhir**, dan admin bisa memperpanjangnya kapan saja. Ini cocok
untuk pegawai kontrak, magang, atau vendor dengan masa kerja tertentu.

**Tangguhkan** menghentikan hak seorang anggota untuk sementara (cuti, penyelidikan) tanpa menghapus perannya;
**Aktifkan lagi** mengembalikan semuanya seperti semula. Alasan penangguhan tercatat di riwayat.

Seminggu sebelum keanggotaan atau peran modul berakhir, Admin Organisasi dan anggota yang bersangkutan diingatkan lewat
lonceng. Anggota yang keanggotaannya sedang tidak berlaku melihat sebabnya di halaman Organisasi.

| Keadaan | Punya hak? | Peran tersimpan? |
|---|---|---|
| Aktif | ya | ya |
| Ditangguhkan | tidak | ya |
| Berakhir | tidak | ya |
| Dikeluarkan | tidak | tidak |

### Siapa boleh apa

Dari halaman organisasi, admin membuka **Siapa boleh apa** (`/organisasi/<kode>/akses`): tabel anggota dan izin per
modul. Ketuk nama anggota untuk melihat semua izinnya beserta **asalnya** (sebagai Admin Organisasi, atau dari peran
modul yang mana); ketuk judul kolom untuk melihat siapa saja yang memiliki satu izin. Halaman ini hanya menampilkan;
peran tetap diubah di daftar anggota. Organisasi lain yang bisa melihat data juga tercantum di bawahnya.

Modul boleh menambahkan **batasan** per anggota, yaitu terhadap data mana izinnya berlaku (mis. di Kabel: hanya aset di
region tertentu). Batasan itu tampil di bawah nama anggota dan di halaman satu anggota. Modul mendaftarkannya begini:

```php
'organisasi' => [
    'batasan' => [
        'kabel' => ['label' => 'Kabel', 'kelas' => BatasanKabel::class], // menerapkan AdeMS\Dapur\Organisasi\BatasanAnggota
    ],
],
```

Kelasnya diambil dari container dan mengembalikan nomor akun => satu kalimat keterangan. dapur-organisasi hanya
menampilkannya; aturan dan pengaturannya tetap milik modul. Admin Organisasi tidak ditampilkan batasannya.

### Hubungan antar organisasi

Di **Organisasi > Hubungan**, sebuah organisasi (pemberi) membuka sebagian datanya untuk dilihat organisasi lain
(penerima) di website yang sama, misalnya pemilik jaringan kepada vendornya. Orang penerima tidak menjadi anggota pemberi,
dan **tidak bisa mengubah apa pun**. Tombolnya hanya tampil bila ada modul yang mendaftarkannya.

1. Pemberi menulis nama atau inisial penerima **persis** seperti yang terdaftar (tidak ada daftar organisasi, supaya
   pemakai website tidak terbongkar), memilih jenis hubungan, data yang dibuka, dan tanggal berakhir.
2. Halaman **Tinjau** menampilkan nama lengkap penerima dan jumlah data yang akan terbuka. Baru sesudah itu disimpan.
3. Penerima menerima atau menolak dalam 14 hari. Sebelum diterima tidak ada yang terbuka.
4. Penerima memilih anggota yang boleh memakainya. Admin Organisasinya selalu bisa. Orang itu juga harus punya izin modul
   yang bersangkutan di organisasinya sendiri.

Pemberi bisa mengubah, menangguhkan, atau mencabut kapan saja, dan berlaku pada permintaan halaman berikutnya. Akses juga
tertutup sendiri sesudah tanggal berakhir dan selama salah satu organisasi nonaktif. Yang sudah dilihat atau disalin tidak
bisa ditarik kembali.

Setiap perubahan tercatat di riwayat kedua organisasi. Nama orang pihak lain tidak disebut; pemberi hanya melihat jumlah
pemakai dan kapan akses terakhir dipakai. Bila Admin Website yang mengaturnya, Admin Organisasi dikabari lewat lonceng.

Modul mendaftarkan jenis hubungannya di konfigurasi, dan menentukan sendiri data mana yang dibuka lewat kelas yang
menerapkan `CakupanHubungan` (lihat `DaftarHubungan` untuk bentuk lengkapnya):

```php
'organisasi' => ['hubungan' => [
    'kabel' => [
        'label'   => 'Kabel',
        'izin'    => 'kabel.aset.lihat',
        'cakupan' => CakupanKabel::class,
        'tingkat' => ['rinci' => ['label' => 'Rinci', 'keterangan' => '...'], 'umum' => ['label' => 'Umum', 'keterangan' => '...']],
        'jenis'   => ['vendor' => ['label' => 'Vendor', 'ikon' => 'tools', 'keterangan' => '...', 'tingkat' => ['rinci', 'umum']]],
    ],
]],
```

Saat membaca data, modul bertanya `KelolaHubungan::dipakaiOleh($userId, $organisasi, 'kabel')`. Hasilnya hanya hubungan yang
sungguh boleh dipakai user itu sekarang.

### Peran buatan

Di **Organisasi > Peran**, Admin Organisasi menyusun peran sendiri: nama, keterangan, dan centang izin per modul.
Misalnya "Teknisi lapangan" yang boleh melihat dan mengubah aset, tetapi tidak mengimpor atau menghapusnya. Peran bawaan
modul tidak bisa diubah, tetapi bisa disalin menjadi peran baru.

- Peran buatan hanya berlaku di organisasi yang membuatnya.
- Mengubah isinya **langsung berlaku** bagi semua pemegangnya.
- Izin yang membutuhkan izin lain ikut mencentangnya (mengubah membutuhkan melihat).
- Peran yang masih dipegang anggota atau ditawarkan di undangan yang menunggu tidak bisa dihapus.
- Izin baru dari pembaruan modul **tidak** masuk sendiri; halaman Peran menandainya sampai peran itu disimpan lagi.

### Menu mengikuti izin

Halaman modul yang menulis kunci `'izin'` pada pendaftaran halamannya di dashboard hanya tampil di menu, dan hanya bisa
dibuka, oleh anggota yang memiliki izin itu di **organisasi yang sedang dipakai**:

```php
'dashboard' => ['halaman' => [
    ['rute' => 'kabel.impor', 'jalur' => '/impor', 'handler' => ImporHandler::class, 'izin' => 'kabel.aset.impor', 'menu' => [...]],
]],
```

### Organisasi aktif

Organisasi yang sedang dipakai tampil di bagian atas menu samping. User yang menjadi anggota beberapa organisasi
menggantinya di situ, atau dengan tombol **Pakai** di halaman Organisasi. Pilihan disimpan di session. Bila organisasi itu dinonaktifkan atau user dikeluarkan, organisasi pertama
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

Admin Organisasi memberikan peran modul kepada anggota lewat **Atur peran modul…** di halaman organisasi. Database
hanya menyimpan nama peran yang diberikan; daftar izin tiap peran tetap di kode modul, jadi memperbaiki izin sebuah
peran cukup dengan memperbarui modulnya. Peran yang tidak lagi didaftarkan modul diabaikan.

Izin boleh ditulis dengan **label pendek**, yang dipakai sebagai judul kolom di halaman Siapa boleh apa:

```php
'kabel.aset.lihat' => ['label' => 'Lihat aset', 'keterangan' => 'Melihat aset dan peta'],
```

Kunci `butuh` menyebut izin lain yang harus ikut dimiliki. Saat menyusun peran buatan, izin itu ikut tercentang:

```php
'kabel.aset.ubah' => ['label' => 'Ubah aset', 'keterangan' => 'Menambah dan mengubah aset', 'butuh' => ['kabel.aset.lihat']],
```

Peran bawaan dan peran buatan sebuah organisasi dibaca dengan `KelolaOrganisasi::daftarIzin($organisasi->id)`.

Di dalam handler, periksa izin sebelum menampilkan atau mengubah data:

```php
$izin = $container->get(AdeMS\Dapur\Organisasi\Izin::class);
if (! $izin->boleh($user->id, $organisasi, 'kabel.aset.ajukan')) {
    return new Laminas\Diactoros\Response\EmptyResponse(403);
}
```

Izin hanya berlaku bila organisasinya aktif dan keanggotaan user berlaku: belum dikeluarkan, tidak ditangguhkan, dan
belum berakhir. Peran modul yang sudah berakhir tidak dihitung. Modul tidak perlu memeriksa hal-hal itu sendiri;
cukup `Izin::boleh()`.

> Konsep ini dikenal sebagai **RBAC** (*role-based access control*): hak diberikan lewat peran, bukan satu per satu
> kepada user. Lihat juga pola [ConfigProvider di Laminas](https://docs.laminas.dev/laminas-config-aggregator/) yang
> dipakai untuk menggabungkan daftar izin dari banyak modul.

## Tabel

Dibuat oleh `php dapur pasang` (awalan dari `'database' => ['awalan_tabel']`):

| Tabel | Isi |
|---|---|
| `organisasi` | kode, lingkup, nama, nama singkat, inisial, aktif, kode logo |
| `organisasi_anggota` | organisasi, user, peran dasar, aktif (anggota yang dikeluarkan tetap disimpan, nonaktif), tanggal berakhir, waktu ditangguhkan |
| `organisasi_peran` | peran modul tiap anggota, dengan tanggal berakhirnya |
| `organisasi_peran_buatan` | peran yang disusun organisasi: nama, keterangan, izin yang dikenal saat terakhir disimpan. Pada anggota dan undangan dicatat sebagai `buatan:<kode>` |
| `organisasi_peran_izin` | izin tiap peran buatan |
| `organisasi_undangan` | undangan: siapa diundang, peran yang ditawarkan, status, batas menjawab |
| `organisasi_hubungan` | akses antar organisasi: pemberi, penerima, jenis, tingkat, status, tanggal berakhir, terakhir dipakai |
| `organisasi_hubungan_anggota` | anggota penerima yang boleh memakai sebuah akses |
| `organisasi_riwayat` | perubahan organisasi, anggota, peran, dan undangan: siapa, kapan, apa |

Akun yang dihapus otomatis keluar dari semua organisasinya.

## Memperbarui dari 1.5 ke 1.6

Cukup `composer update "adems/*"` lalu hapus cache konfigurasi semua website. Tidak ada perubahan database. Yang baru:
batasan dari modul di halaman Siapa boleh apa (lihat di atas).

## Memperbarui dari 1.4 ke 1.5

1. Naikkan versinya di `composer.local.json` menjadi `"adems/dapur-organisasi": "^1.5"`, lalu `composer update "adems/*"`.
2. **Wajib:** `php dapur pasang` (atau `php dapur pasang --website=<domain>`). Yang ditambahkan: tabel
   `organisasi_hubungan` dan `organisasi_hubungan_anggota`. Tidak ada data yang diubah. Sebelum pasang, semuanya berjalan
   seperti 1.4.
3. Hapus cache konfigurasi semua website, seperti di bawah.

## Memperbarui dari 1.3 ke 1.4

1. Naikkan versinya di `composer.local.json` menjadi `"adems/dapur-organisasi": "^1.4"`, lalu `composer update "adems/*"`.
   Butuh `adems/dapur-dashboard` ^2.20.
2. **Wajib:** `php dapur pasang` (atau `php dapur pasang --website=<domain>`). Yang ditambahkan: kolom `logo` di tabel
   `organisasi`. Tidak ada data yang diubah. Sebelum pasang, semuanya berjalan kecuali logo.
3. Hapus cache konfigurasi semua website: `vendor/bin/dapur-website clear-config-cache --semua` (atau `composer
   clear-config-cache` bila tanpa multi-website).

Hak anggota yang sudah ada tidak berubah. Izin `organisasi.*` muncul sebagai izin baru di halaman Peran dan baru berlaku
sesudah diberikan.

## Memperbarui dari 1.2 ke 1.3

1. Naikkan versinya di `composer.local.json` menjadi `"adems/dapur-organisasi": "^1.3"`, lalu `composer update "adems/*"`.
   Butuh `adems/dapur-dashboard` ^2.19.
2. **Wajib:** `php dapur pasang` (atau `php dapur pasang --website=<domain>`). Yang ditambahkan: tabel
   `organisasi_peran_buatan` dan `organisasi_peran_izin`. Tidak ada data yang diubah. Sebelum pasang, semuanya berjalan
   seperti 1.2, tanpa peran buatan.
3. Nama tampilan admin organisasi menjadi **Admin Organisasi**, supaya tidak tertukar dengan Admin Website. Nilai di
   database tetap `admin`.

Bagi penulis modul: peran seorang anggota kini bisa berupa `buatan:<kode>`. Pakai `Izin::boleh()` untuk memeriksa hak,
bukan nama perannya.

## Memperbarui dari 1.1 ke 1.2

Butuh `adems/dapur-user` ^2.15. Tidak ada perubahan tabel. Bila dua akun digabungkan (Gabungkan akun di dapur-user),
keanggotaan organisasi dan undangan akun yang ditutup kini pindah ke akun yang dipertahankan. Bila keduanya anggota
organisasi yang sama:

- peran yang lebih rendah dipakai, kecuali organisasi itu akan kehilangan admin tetap terakhirnya;
- penangguhan di salah satu akun tetap berlaku, dan tanggal berakhir yang lebih dekat dipakai;
- peran modul keduanya disatukan;
- keanggotaan yang sudah dikeluarkan tidak dihitung.

## Memperbarui dari 1.0 ke 1.1

1. Naikkan versinya di `composer.local.json` menjadi `"adems/dapur-organisasi": "^1.1"`, lalu `composer update`.
2. **Wajib:** perbarui tabelnya dari folder inti: `php dapur pasang` (atau `php dapur pasang --website=<domain>`).
   Yang ditambahkan: tabel `organisasi_undangan`, kolom `berakhir` dan `ditangguhkan_pada` di `organisasi_anggota`,
   kolom `berakhir` di `organisasi_peran`. Tidak ada data yang diubah atau dihapus.
3. Hapus cache konfigurasi: `composer clear-config-cache`.

Sebelum langkah 2 dijalankan, organisasi tetap berjalan seperti 1.0 (anggota dan izin yang ada tidak terganggu);
hanya mengundang, masa berlaku, dan penangguhan yang belum bisa dipakai, dan halaman organisasi menampilkan
pengingatnya.

Yang berubah bagi pemakai:

- **Menambah anggota kini lewat undangan.** Anggota lama tidak terpengaruh.
- Email anggota yang tampil di halaman organisasi adalah email yang dipilih user untuk website itu (bila ada), bukan
  selalu email utamanya.

Yang berubah bagi penulis modul:

- `KelolaOrganisasi::keanggotaan()` kini juga mengembalikan `berlaku`, `status`, `berakhir`, `ditangguhkan`, dan
  `peran_rinci`; `peran_modul` hanya berisi peran yang sedang berlaku. Kunci `aktif` tetap berarti "belum
  dikeluarkan", jadi untuk memeriksa hak pakailah `berlaku`, atau lebih baik `Izin::boleh()`.
- `Izin::boleh()`, `Izin::izinUser()`, dan `OrganisasiAktif::untuk()` tidak berubah bentuknya, tetapi kini hanya
  menghitung keanggotaan yang berlaku.
- `KelolaOrganisasi::tambahAnggota()` masih ada untuk menjadikan anggota tanpa undangan (admin pertama, perintah
  terminal); halaman organisasi tidak memakainya lagi untuk orang lain. Undangan ada di kelas `KelolaUndangan`.

## Lisensi

BSD-3-Clause. Lihat [LICENSE.md](LICENSE.md).
