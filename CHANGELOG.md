# Changelog

Semua perubahan penting pada TRACE dicatat di file ini.

Formatnya mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/). Versi mengikuti tag git di repositori; tag `v*` juga memicu rilis aplikasi desktop (lihat [desktop/RELEASE.md](desktop/RELEASE.md)). Nama dalam tanda kurung adalah akun GitHub penulis perubahan.

Kategori yang dipakai:

- **Ditambahkan**: fitur baru.
- **Diubah**: perubahan perilaku atau tampilan fitur yang sudah ada.
- **Diperbaiki**: perbaikan bug.
- **Dokumentasi**: perubahan dokumentasi.
- **Test**: perubahan test tanpa mengubah perilaku aplikasi.

---

## [Belum dirilis]

### Test

- Test baru yang menjaga deklarasi tool agen (`AgentToolDeclarationsTest`), kelengkapan terjemahan English dan Bahasa Indonesia termasuk placeholder (`TranslationParityTest`), serta relasi dan foreign key database (`DatabaseSchemaTest`) tetap sesuai dokumentasi. (HimawanRakha)
- Seluruh test suite Laravel kini lulus di Windows. Pembuatan kunci RSA di `GitHubAppClientTest` memakai konfigurasi OpenSSL sementara bila PHP tidak memilikinya, dan test yang membutuhkan path POSIX atau izin symlink dilewati dengan alasan yang jelas. (Pr4dh1pt4)
- Test startup browser worker memakai *junction* di Windows sehingga tidak lagi gagal dengan `EPERM`. (Pr4dh1pt4)
- Test baru untuk `RepositoryDiff`, `PhpReadabilityReview`, `GuidedRunInput`, dan `WebsiteReview`. (Pr4dh1pt4)
- Test baru untuk perintah artisan `user:role`, `autoqa:create-operator` (validasi input), dan `qa:report`, isi serta sanitasi laporan Markdown `RunReport`, dan `RunDiagnostics` (konteks log dan penyimpanan riwayat percobaan model). (Pr4dh1pt4)
- Test baru untuk halaman admin pengelolaan role (admin tidak bisa mengubah role sendiri, role tidak dikenal ditolak), redirect URL proyek lama berbasis ID ke URL berbasis slug, dan kontrak JSON schema `QaDecisionSchemas` yang dikirim ke penyedia model. (Pr4dh1pt4)
- Test baru untuk unduhan laporan Markdown, PDF, dan diagnostik guided run: hanya pemilik proyek yang bisa mengunduh, header `no-store` dan `nosniff`, urutan langkah, serta tidak ada `diagnostic_id` atau kredensial yang bocor. (Pr4dh1pt4)
- Test baru untuk ringkasan AI laporan (`ReportBrief`): hanya statistik run yang dikirim ke model, jawaban model tidak valid ditolak, batas 800 karakter, cache per bahasa, dan rate limit. Test perhitungan skor, kategori severity, dan perbandingan dengan run sebelumnya di `ReportAnalytics`. (Pr4dh1pt4)
- Unit test `worker/test/frontend.test.mjs` untuk `summarizeFrontEnd`, `inspectHardening`, dan `measurePerformance`. Berjalan tanpa Chromium, sehingga logika penilaian header keamanan juga teruji di Windows. (Pr4dh1pt4)

### Dokumentasi

- `docs/AGENT_TOOLS.md`: referensi 18 tool agen QA browser dan agen perbaikan, diambil dari deklarasi di kode. (HimawanRakha)
- `docs/DATABASE.md`: skema database, diagram relasi, dan alur data satu run. (HimawanRakha)
- `docs/QA_REVIEW.md`: laporan pengujian manual dan review UI website TRACE produksi, Run #1 sampai #8. (HimawanRakha)
- `docs/ENV_REFERENCE.md`: penjelasan setiap variabel `.env` beserta nilai bawaannya. (Pr4dh1pt4)
- `docs/LOCAL_SETUP_WINDOWS.md`: panduan menjalankan TRACE di Windows. (Pr4dh1pt4)
- `docs/TROUBLESHOOTING.md`: pesan error yang sering muncul dan solusinya. (Pr4dh1pt4)
- `docs/TESTING.md`: cara menjalankan dan menulis test serta cakupan CI. (Pr4dh1pt4)
- `CONTRIBUTING.md`: alur branch, format commit, dan pull request. (Pr4dh1pt4)
- `docs/DEMO.md`: skenario demo memakai website contoh berisi bug yang sudah diketahui. (Pr4dh1pt4)
- Template issue (laporan bug dan usulan fitur) dan template pull request di `.github/`. (Pr4dh1pt4)
- `SECURITY.md`: kebijakan pelaporan celah keamanan, ruang lingkup, dan ringkasan perlindungan yang sudah ada. (Pr4dh1pt4)
- README menautkan panduan-panduan di atas, dan perintah `queue:work` memakai `--timeout=3600` sesuai batas waktu job QA. (Pr4dh1pt4)

---

## [1.1.0] - 2026-12-14

### Ditambahkan

- Mode target localhost hibrida: *direct localhost* dan melalui tunnel, lengkap dengan perintah tunnel siap salin dan pengecekan koneksi. (najibhrd25)
- Laporan QA yang lebih lengkap: ekspor PDF, skor QA, grafik tingkat keparahan, ringkasan eksekutif dari AI, dan perbandingan laporan antar-run. (Renggosakti)
- Aplikasi desktop: pembaruan otomatis (*auto-update*) dengan kebijakan pembaruan, pengendali updater, dan informasi di jendela About. (hisyamssyr)
- Workflow GitHub Actions untuk membangun rilis desktop Windows setiap kali tag versi dibuat. (hisyamssyr)

### Diubah

- Semua website lokal baru wajib diuji melalui Cloudflare quick tunnel (`https://*.trycloudflare.com`). Proyek lama dengan mode direct localhost diminta bermigrasi. (hisyamssyr)

### Dokumentasi

- Perilaku auto-update dan proses rilis aplikasi desktop. (hisyamssyr)

---

## [1.0.0] - 2026-12-13

Rilis pertama, mencakup pengembangan sejak 2026-10-13.

### Ditambahkan

**Fondasi aplikasi**

- Aplikasi Laravel 13 dan Livewire 4 dengan browser worker Playwright untuk menguji website, mengusulkan perbaikan, dan membuka pull request. (irfansandyy)
- Antarmuka dua bahasa (Inggris dan Bahasa Indonesia) dan mode gelap. (irfansandyy)
- Pendaftaran akun dan reset kata sandi dengan kode. (irfansandyy)
- Foto profil pengguna. (irfansandyy)

**Pengujian dan perbaikan**

- Pilihan mode run: hanya pengecekan, atau pengecekan disertai perbaikan. (irfansandyy)
- Katalog aturan QA per sektor, kemudian diperluas menjadi katalog aturan versi 2. (irfansandyy)
- Tinjauan repositori: pengecekan advisori dependensi dan keterbacaan kode PHP. (irfansandyy)
- Memori QA per proyek yang mengingat hasil run sebelumnya berdasarkan commit, dipakai di tinjauan browser dan perbaikan. (irfansandyy)
- Akun test website untuk menguji halaman yang memerlukan login, dengan penyamaran kredensial di laporan. (irfansandyy)
- Dukungan akun test berbasis username selain email. (hisyamssyr)
- Sandbox terisolasi (Docker) untuk agen perbaikan menjalankan composer, npm, dan test. (irfansandyy)
- Laporan QA dalam Markdown melalui perintah `php artisan qa:report {run}`. (Renggosakti)

**Model AI**

- Koneksi model per pengguna: model server, Google AI Studio yang dikelola server, OpenAI, Anthropic, Gemini, DeepSeek, dan API kompatibel lainnya. (irfansandyy)
- Rotasi beberapa API key Google AI Studio dan hierarki model cadangan, dengan Senopati sebagai cadangan terakhir. (irfansandyy)
- Dukungan model *thinking* dan streaming token langsung (SSE) dari model ke antarmuka. (irfansandyy)
- Google AI Studio yang dikelola server menjadi penyedia bawaan untuk akun baru. (irfansandyy)

**GitHub**

- Integrasi GitHub App: membaca kode sumber, membuat branch perbaikan, dan membuka draft pull request. (irfansandyy)
- Workspace repositori dengan daftar pull request, tinjauan perubahan, dan editor kode. (irfansandyy)
- Menghubungkan akun GitHub pengguna dan pemberian akses repositori per pengguna. (irfansandyy)

**Antarmuka**

- Halaman error bermerek untuk 403, 404, 419, 429, 500, dan 503. (HimawanRakha)
- Set favicon dan warna tema browser. (HimawanRakha)
- Judul tab browser mengikuti panel dan run yang sedang dibuka. (HimawanRakha)
- Stylesheet cetak untuk laporan run. (HimawanRakha)

**Akses dan administrasi**

- Role `admin` dan `operator` (Spatie Permission), halaman admin pengguna, dan perintah `php artisan user:role`. (Renggosakti)

**Aplikasi desktop**

- Aplikasi desktop Electron untuk Windows yang membuka TRACE dan terkunci ke server production, lengkap dengan ikon dan skrip pembuat ikon. (hisyamssyr)

**Infrastruktur**

- CI/CD GitHub Actions: smoke test pada setiap pull request dan deploy otomatis ke Azure VM setelah merge ke `main`. (irfansandyy)
- Skrip deploy dan sinkronisasi `.env` production beserta test-nya. (irfansandyy)

### Diubah

- Tampilan dashboard dirombak dan dirapikan; scrollbar, select, bagian lipat (*disclosure*), dan menu sidebar diseragamkan. (irfansandyy)
- Server production dipindahkan ke wilayah Asia Tenggara. (irfansandyy)
- Batas waktu model, streaming, antrean, dan perbaikan dinaikkan hingga 20 menit atau lebih untuk run yang panjang. (irfansandyy)
- Skema alat (*tool*) model, pencocokan form login, penunjukan lokasi error, dan pemulihan dari respons 429/503 diperbaiki. (irfansandyy)
- Penalaran model ditingkatkan dengan pelacakan kuota per model dan per key Google AI Studio. (irfansandyy)
- Favicon memakai logo ringkas dan warna tema merek. (HimawanRakha)
- Sandbox Docker menjadi mode bawaan agen perbaikan. (Renggosakti)
- Menu bar aplikasi desktop dihapus. (hisyamssyr)

### Diperbaiki

- Koneksi GitHub dan layanan yang terhubung dengannya, termasuk pipeline CI/CD. (irfansandyy)
- Alur perbaikan otomatis yang sebelumnya gagal di beberapa tahap. (irfansandyy)
- Kesalahan respons API model. (irfansandyy)
- Sandbox Docker yang gagal dijalankan. (irfansandyy)
- Model yang terus berpikir tanpa batas. (irfansandyy)
- Ringkasan keluaran agen dan beberapa bagian laporan yang tidak bisa dibuka. (irfansandyy)
- Bagian laporan yang terlipat kini ikut terbuka saat dicetak. (HimawanRakha)
- Teks halaman error disesuaikan dengan gaya bahasa merek. (HimawanRakha)
- Test yang bergantung pada isi `.env` lokal dan sisa penanda konflik merge di test. (irfansandyy)

### Dokumentasi

- Dokumentasi dan bantuan untuk pengguna akhir. (irfansandyy)
- Panduan pengguna lengkap, daftar pengembang, dan screenshot antarmuka di README. (najibhrd25)
- Panduan setup, build, dan keamanan aplikasi desktop. (hisyamssyr)

### Test

- Test untuk halaman error, favicon, dan judul halaman. (HimawanRakha)
- Test aplikasi desktop: penguncian server, aturan navigasi, dan halaman error. (hisyamssyr)

---

[Belum dirilis]: https://github.com/irfansandyy/auto-qa-app/compare/v1.1.0...main
[1.1.0]: https://github.com/irfansandyy/auto-qa-app/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/irfansandyy/auto-qa-app/commits/v1.0.0
