<?php

declare(strict_types=1);

namespace AdeMS\Dapur\Organisasi\Test;

use AdeMS\Dapur\Dashboard\Beranda\Pemberitahuan;
use AdeMS\Dapur\Dashboard\Notifikasi\Notifikasi;
use AdeMS\Dapur\Organisasi\KelolaOrganisasi as K;
use AdeMS\Dapur\Organisasi\Notifikasi\SumberOrganisasi;
use AdeMS\Dapur\User\User;
use DateTimeZone;
use Laminas\Diactoros\ServerRequest;

/** Notifikasi lonceng dari organisasi: undangan, jawaban undangan, dan yang segera berakhir. */
final class SumberOrganisasiTest extends Basis
{
    /** @return list<Notifikasi> */
    private function lonceng(int $userId): array
    {
        $sumber = new SumberOrganisasi($this->kelola, $this->undangan, self::LINGKUP, '/organisasi', new DateTimeZone('Asia/Jakarta'));

        return $sumber->daftar((new ServerRequest())->withAttribute(User::class, $this->user->cariId($userId)), 200);
    }

    public function testUndanganJawabanDanYangSegeraBerakhir(): void
    {
        $o = $this->kelola->buat(self::LINGKUP, 'PT "Contoh" <Jaya>', '', '', 1, 1);
        self::assertSame([], $this->lonceng(1));
        self::assertSame([], (new SumberOrganisasi($this->kelola, $this->undangan, self::LINGKUP, '/organisasi', new DateTimeZone('UTC')))->daftar(new ServerRequest(), 200), 'tanpa user');

        // Undangan: tugas dengan tombol Terima dan Tolak yang mengirim ke halaman Organisasi.
        $u = $this->undangan->undang($o, $this->user->cariId(2), 'b@contoh.test', K::PERAN_ANGGOTA, ['kabel.teknisi'], '2027-03-31', 1);
        $n = $this->lonceng(2);
        self::assertCount(1, $n);
        self::assertSame('undangan:' . $u['kode'], $n[0]->kunci);
        self::assertSame('Undangan bergabung ke PT "Contoh" <Jaya>', $n[0]->judul);
        self::assertSame('Dari Nama A · sebagai anggota · berlaku sampai 31 Mar 2027 · jawab sebelum 28 Des 2026', $n[0]->keterangan);
        self::assertSame('2026-12-14 10:00', $n[0]->waktuTeks, 'waktu dalam zona tampilan');
        self::assertTrue($n[0]->tugas);
        self::assertSame('/organisasi', $n[0]->tautan);
        self::assertSame(['Terima', 'Tolak'], array_column($n[0]->aksi, 'label'));
        self::assertSame(['aksi' => 'undangan_terima', 'undangan' => $u['kode']], $n[0]->aksi[0]['isi']);
        self::assertSame('post', $n[0]->aksi[1]['metode']);
        self::assertStringContainsString('PT &quot;Contoh&quot; &lt;Jaya&gt;', $n[0]->aksi[1]['konfirmasi'], 'nama organisasi di-escape di teks konfirmasi');
        self::assertSame([], $this->lonceng(1), 'pengundang belum dikabari apa pun');
        self::assertSame([], $this->lonceng(3));

        // Diterima: undangannya hilang dari lonceng b, pengundang dikabari selama seminggu.
        $this->undangan->terima($u['kode'], 2);
        $this->jam('+1 hour');
        self::assertSame([], $this->lonceng(2));
        $n = $this->lonceng(1);
        self::assertCount(1, $n);
        self::assertSame('hasil:' . $u['kode'], $n[0]->kunci);
        self::assertStringStartsWith('Nama B menerima undangan ke ', $n[0]->judul);
        self::assertSame(Pemberitahuan::SUKSES, $n[0]->tingkat);
        self::assertSame('/organisasi/' . $o->kode, $n[0]->tautan);
        self::assertFalse($n[0]->tugas);
        $this->jam('+8 days');
        self::assertSame([], $this->lonceng(1), 'kabar jawaban hilang sesudah seminggu');

        // Ditolak.
        $t = $this->undangan->undang($o, $this->user->cariId(3), 'c@contoh.test', K::PERAN_ANGGOTA, [], null, 1);
        $this->undangan->tolak($t['kode'], 3);
        $n = $this->lonceng(1);
        self::assertStringStartsWith('Nama C menolak undangan', $n[0]->judul);
        self::assertSame(Pemberitahuan::PERINGATAN, $n[0]->tingkat);

        // Segera berakhir: admin diingatkan tentang anggotanya, anggota tentang dirinya.
        $this->jam('2027-03-28 03:00:00');
        $admin = array_values(array_filter($this->lonceng(1), static fn (Notifikasi $x): bool => str_starts_with($x->kunci, 'berakhir:')));
        self::assertCount(1, $admin);
        self::assertSame('Keanggotaan Nama B di PT "Contoh" <Jaya> berakhir 3 hari lagi', $admin[0]->judul);
        self::assertStringContainsString('Berlaku sampai 31 Mar 2027', $admin[0]->keterangan);
        self::assertSame(Pemberitahuan::PERINGATAN, $admin[0]->tingkat);
        $saya = $this->lonceng(2);
        self::assertCount(1, $saya);
        self::assertStringStartsWith('Keanggotaan Anda di ', $saya[0]->judul);
        self::assertStringContainsString('Hubungi Admin Organisasi', $saya[0]->keterangan);

        // Peran modul yang segera berakhir.
        $this->kelola->aturMasaBerlaku($o, 2, null, 1);
        $this->kelola->aturPeranModul($o, 2, ['kabel.teknisi'], 1, '', ['kabel.teknisi' => '2027-03-28']);
        $n = array_values(array_filter($this->lonceng(1), static fn (Notifikasi $x): bool => str_starts_with($x->kunci, 'berakhir:')));
        self::assertSame(['Peran Kabel: Teknisi untuk Nama B di PT "Contoh" <Jaya> berakhir hari ini'], array_map(static fn (Notifikasi $x): string => $x->judul, $n));
    }
}
