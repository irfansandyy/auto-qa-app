# Laporan pengujian dan review website TRACE

Dokumen ini mencatat pengujian manual dan review UI yang dilakukan pada website TRACE produksi (`https://trace-agentic.southeastasia.cloudapp.azure.com`) pada 9 sampai 12 Desember 2026, beserta perbaikan yang sudah masuk ke repositori. Tujuannya agar hasil pengujian dapat diulang dan diperiksa oleh anggota tim lain.

Penguji: Himawan Rakha Badra (HimawanRakha).

## Daftar isi

- [Lingkup dan lingkungan](#lingkup-dan-lingkungan)
- [Skenario uji fungsional](#skenario-uji-fungsional)
- [Run QA pada proyek demo](#run-qa-pada-proyek-demo)
- [Analisis Run #8](#analisis-run-8)
- [Temuan review UI](#temuan-review-ui)
- [Catatan lain](#catatan-lain)
- [Cara mengulang pengujian](#cara-mengulang-pengujian)

## Lingkup dan lingkungan

| Item | Nilai |
|---|---|
| Website yang diuji | TRACE produksi di Azure VM |
| Proyek demo | **TRACE Demo**, repositori `irfansandyy/autoqa-demo-target`, target `http://20.2.97.87` |
| Browser | Chromium (desktop 1440x900) dan emulasi ponsel 375x812 |
| Bahasa antarmuka | English dan Bahasa Indonesia |
| Tema | Dark dan Light |
| Akun | Akun pengguna biasa (bukan admin). Password tidak pernah dicatat di dokumen ini. |

Yang **tidak** diuji: halaman admin pengelolaan role, aplikasi desktop di folder `desktop/`, dan instalasi GitHub App baru.

## Skenario uji fungsional

| ID | Skenario | Langkah singkat | Hasil yang diharapkan | Hasil |
|---|---|---|---|---|
| F-01 | Masuk | Buka `/login`, isi email dan password, tekan **Sign in** | Masuk ke halaman Runs proyek terakhir | Lulus |
| F-02 | Halaman daftar | Buka `/register` | Form nama, email, password, konfirmasi tampil; tombol **Create account** | Lulus |
| F-03 | Lupa password | Buka `/forgot-password`, isi email | Pesan bahwa kode dikirim; tautan **Back to sign in** | Lulus |
| F-04 | Daftar proyek | Buka panel Projects | Proyek tampil dengan URL website dan repositori; tombol **New project**, **Open runs**, **Edit project** | Lulus |
| F-05 | Cek koneksi | Tekan **Check connection** di halaman Runs | Status *Ready* untuk target publik | Lulus |
| F-06 | Run setup | Buka **Run setup**, ganti mode dan depth, lalu **Reset setup** | Pengaturan tersimpan per proyek dan bisa dikembalikan | Lulus |
| F-07 | Menjalankan run | Tekan **Start check and fix** | Run baru berstatus *Queued* lalu *Running*, aktivitas model bertambah langsung | Lulus |
| F-08 | Detail run | Buka Run #8, buka dan tutup setiap bagian | Semua bagian (rule, skenario, temuan, perbaikan, verifikasi, aktivitas, cakupan, timeline, bukti) bisa dibuka | Lulus |
| F-09 | Changes | Buka panel Changes untuk Run #8 | Diff berkas yang diubah dan tautan pull request tampil | Lulus |
| F-10 | Repositori | Buka File explorer, Git, Pull requests | Pohon berkas, branch `agent/fix-…`, dan PR hasil perbaikan tampil | Lulus |
| F-11 | Rule Engine | Cari rule, filter sektor dan severity, simpan QA focus | Hasil tersaring; QA focus tersimpan | Lulus |
| F-12 | Settings | Ganti bahasa ke Bahasa Indonesia dan tema ke Light | Antarmuka berganti ke bahasa dan tema yang dipilih | Lulus |

## Run QA pada proyek demo

Waktu dalam UTC. Kolom rule berisi jumlah *passed / failed / skipped*.

| Run | Mulai | Status | Rule | Temuan | Catatan |
|---|---|---|---|---|---|
| #1 | 09 Des 13:37 | Report ready | 5 / 1 / 1 | 27 | Hanya 1 halaman yang dijelajahi |
| #2 | 09 Des 15:21 | Report ready | 16 / 6 / 1 | 27 | |
| #3 | 09 Des 16:23 | Report ready | 16 / 6 / 1 | 28 | 40 langkah, 7m07s |
| #4 | 10 Des 12:17 | Suggestion ready | 16 / 6 / 1 | 28 | 93 langkah, 4m32s |
| #5 | 10 Des 16:16 | Suggestion ready | 16 / 6 / 1 | 29 | 148 langkah, 27m32s |
| #6 | 10 Des 17:43 | Failed | 6 / 5 / 0 | 6 | Worker melewati batas waktu setelah 59m04s |
| #7 | 11 Des 12:26 | Ready for review | 16 / 6 / 1 | 27 | 117 langkah, 22m33s, 10 cek sandbox, PR dibuat |
| #8 | 12 Des 15:14 | Ready for review | 21 / 1 / 1 | 2 | 105 langkah, 11m23s, 8 cek sandbox, PR dibuat dan di-merge |

Run #1 sampai #7 memakai commit sumber `383bc8e`. Run #8 memakai commit `feee6a0`, yaitu commit setelah perbaikan dari Run #7 di-merge. Jumlah temuan turun dari 27 menjadi 2 dan rule yang gagal turun dari 6 menjadi 1.

## Analisis Run #8

Run ID `run-8`, commit sumber `feee6a061124fc93927c0f00b4e7b34762385f63`, mode *Check and fix*.

Dua temuan yang tersisa:

| No | Temuan | Keterangan |
|---|---|---|
| 173 | Website target belum memakai HTTPS | Masalah infrastruktur (sertifikat TLS di server target). Model mencatatnya sebagai temuan yang tidak bisa diperbaiki dari kode repositori. |
| 174 | Inline style melanggar Content-Security-Policy `style-src 'self'` | Model mengusulkan memindahkan style inline ke berkas CSS. Patch lulus verifikasi sandbox. |

Hasil verifikasi Docker sandbox untuk patch final:

| Cek | Hasil |
|---|---|
| `vendor/bin/pint --test` | Lulus, 26 berkas |
| `vendor/bin/phpunit` | Lulus, 12 test, 149 assertion |
| `composer audit` | Tidak ada kerentanan |
| `php -l` | Lulus, 4 berkas |
| `sandbox_http_check` | `/` 302, `/login` 200, `/register` 200, `/dashboard` 302, `/build/assets/app.css` 200, `/up` 200 |

Model menyelesaikan perbaikan, tetapi diff tetap ditinjau manual sebelum PR di-merge.

## Temuan review UI

Temuan berikut ditemukan saat review manual, lalu diperbaiki tanpa mengubah fungsi aplikasi. Perbaikannya masuk lewat branch `feat/ui-polish-himawan`.

| No | Temuan | Dampak | Perbaikan | Commit |
|---|---|---|---|---|
| UI-1 | Alamat yang tidak ada (mis. `/settings`) menampilkan halaman 404 bawaan Laravel tanpa navigasi kembali | Pengguna terjebak dan harus mengetik ulang alamat | Halaman error bermerek untuk 403, 404, 419, 429, 500, dan 503 dengan tombol **Back to workspace** dan **Open help**, dalam dua bahasa | `72d1321`, `df154c2` |
| UI-2 | Tab browser tidak punya ikon | Sulit menemukan tab TRACE di antara banyak tab | Favicon SVG, ICO, dan apple-touch-icon dari logo ringkas, plus `theme-color` per tema | `7b7c423`, `678a537` |
| UI-3 | Semua tab berjudul sama | Tidak bisa membedakan tab Runs, Changes, atau run tertentu | Judul tab mengikuti panel dan nomor run, misalnya `Run #8 · TRACE Demo · TRACE` | `64ae1e0` |
| UI-4 | Mencetak laporan run ikut mencetak sidebar, dan bagian yang tertutup tidak tercetak | Laporan cetak tidak lengkap | Stylesheet cetak yang menyembunyikan navigasi dan membuka semua bagian run | `4d0115b`, `8aeb970` |

Test untuk perbaikan ini ada di `tests/Feature/UiPolishTest.php`.

## Catatan lain

- Run #6 gagal karena worker melewati batas waktu. Penyebabnya ditampilkan di bagian atas halaman run, lalu run baru dimulai dengan **Start check and fix**.
- Run #1 hanya menjelajahi satu halaman dan memeriksa 7 rule. Mulai Run #2 cakupannya naik menjadi 23 rule.
- Bagian **Model activity** pada run panjang (lebih dari 100 langkah) cukup panjang; tombol **Expand all** dan **Collapse all sections** membantu membacanya.
- Di tampilan ponsel, navigasi sidebar berpindah ke grid tombol di atas halaman dan daftar Recent runs menjadi menu pilihan.
- Status run selalu ditampilkan bersama teks label, tidak hanya warna, sehingga tetap terbaca oleh pengguna buta warna.

## Cara mengulang pengujian

1. Masuk ke TRACE dengan akun sendiri. Jangan memakai akun anggota lain.
2. Buat proyek dengan website dan repositori uji, atau minta akses ke proyek **TRACE Demo**.
3. Jalankan skenario F-01 sampai F-12 di atas dan catat hasilnya.
4. Untuk menguji perbaikan UI secara lokal:

```powershell
php artisan test tests/Feature/UiPolishTest.php
```

5. Untuk memastikan dokumentasi tool dan database masih sesuai kode:

```powershell
php artisan test tests/Unit/AgentToolDeclarationsTest.php tests/Feature/DatabaseSchemaTest.php tests/Feature/TranslationParityTest.php
```

## Lihat juga

- [TESTING.md](TESTING.md): cara menjalankan seluruh test.
- [DEMO.md](DEMO.md): skenario demo dengan website contoh.
- [AGENT_TOOLS.md](AGENT_TOOLS.md): tool yang dipakai agen saat run.
- [DATABASE.md](DATABASE.md): tempat hasil run disimpan.
