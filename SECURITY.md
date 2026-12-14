# Kebijakan Keamanan

TRACE membuka website milik orang lain, menyimpan API key dan kredensial GitHub, serta menjalankan kode repositori target di dalam container. Karena itu laporan celah keamanan kami tangani lebih dulu daripada bug biasa.

## Versi yang didukung

| Versi | Status |
|---|---|
| `main` (dideploy otomatis ke server production) | Didukung |
| `v1.1.0` (rilis desktop terbaru) | Didukung |
| `v1.0.0` dan sebelumnya | Tidak didukung, perbarui ke rilis terbaru |

Perbaikan keamanan dikerjakan di `main`. Aplikasi desktop mendapat perbaikan lewat rilis berikutnya.

## Cara melaporkan celah keamanan

**Jangan membuat issue publik, pull request, atau diskusi untuk celah keamanan.** Laporan publik memberi tahu penyerang sebelum perbaikannya siap.

1. Buka tab **Security** di repositori ini, lalu pilih **Report a vulnerability** untuk mengirim laporan privat ke maintainer.
2. Bila tombol itu tidak tersedia, hubungi maintainer ([@irfansandyy](https://github.com/irfansandyy)) secara privat lewat kontak di profil GitHub-nya dan minta jalur pengiriman laporan.

Sertakan dalam laporan:

- bagian yang terdampak (aplikasi Laravel, browser worker, repair runner, aplikasi desktop, atau workflow deploy);
- versi atau commit yang diuji;
- langkah reproduksi sesingkat mungkin;
- dampak yang Anda perkirakan, misalnya data siapa yang bisa dibaca atau diubah.

Jangan menyertakan API key, token, atau data pribadi asli. Pakai nilai contoh.

## Yang bisa Anda harapkan

- Konfirmasi bahwa laporan diterima dalam 7 hari.
- Penilaian awal (diterima, perlu info tambahan, atau bukan celah keamanan) dalam 14 hari.
- Kabar perkembangan sampai perbaikan dideploy ke `main`.
- Nama Anda dicantumkan di [CHANGELOG.md](CHANGELOG.md) bila Anda menginginkannya.

TRACE dikembangkan oleh tim mahasiswa, jadi waktu di atas adalah target, bukan jaminan.

## Ruang lingkup

Termasuk dalam ruang lingkup:

- Akses ke proyek, run, laporan, bukti (screenshot dan trace), atau foto profil milik pengguna lain.
- Kebocoran API key model, kredensial GitHub, akun test website, atau `diagnostic_id` ke pengguna lain, log, atau file unduhan.
- Cara membuat browser worker membuka alamat jaringan privat, loopback, atau link-local dalam mode publik (SSRF).
- Akses ke endpoint browser worker tanpa `BROWSER_WORKER_TOKEN` yang benar.
- Kode repositori target yang bisa keluar dari container repair runner, mengakses jaringan saat verifikasi, atau mengubah file di host.
- Patch atau pull request otomatis yang bisa dipaksa mengubah repositori selain yang sudah diizinkan lewat GitHub App.
- Peningkatan hak akses dari operator ke admin.
- XSS dari isi website yang dites, jawaban model AI, atau teks laporan.

Di luar ruang lingkup:

- Bug pada website yang Anda tes memakai TRACE. Laporkan ke pemilik website tersebut.
- Temuan yang membutuhkan akses ke server, file `.env`, atau akun admin yang sudah dikuasai.
- Celah di layanan pihak ketiga (GitHub, Google AI Studio, Cloudflare, penyedia model lain).
- Kurangnya header keamanan tanpa contoh serangan yang bisa dijalankan.
- Serangan kehabisan kuota model AI atau rate limit yang hanya merugikan akun penyerang sendiri.
- Hasil pemindai otomatis tanpa bukti dampak.

## Perlindungan yang sudah ada

Ringkasan ini membantu menilai apakah temuan Anda melewati salah satu lapisan berikut:

- **Rahasia tersimpan terenkripsi.** API key model, kredensial GitHub, akun test website, dan kredensial target run dienkripsi dengan `APP_KEY`.
- **Kepemilikan data.** Laporan, bukti, dan diagnostik hanya bisa dibuka pemilik proyek. Pengguna lain mendapat 404, dan unduhan memakai `Cache-Control: no-store, private` serta `X-Content-Type-Options: nosniff`.
- **Kebijakan jaringan browser worker.** Mode publik hanya mengizinkan alamat unicast yang bisa dirutekan secara global. Alamat lokal memerlukan mode lokal dan origin yang disetujui administrator di `AUTOQA_LOCAL_TARGETS`.
- **Token worker.** Setiap request ke browser worker membutuhkan `BROWSER_WORKER_TOKEN` minimal 24 karakter, yang dibandingkan dengan perbandingan waktu-konstan.
- **Isolasi repair runner.** Container berjalan sebagai user non-root dengan `--cap-drop ALL`, `no-new-privileges`, batas memori, CPU, dan jumlah proses. Langkah verifikasi berjalan dengan `--network none`. Kode target tidak pernah dijalankan di host. Detailnya ada di [docs/REPAIR_RUNNER.md](docs/REPAIR_RUNNER.md).
- **Akses GitHub.** Perubahan hanya bisa dikirim ke repositori tempat GitHub App dipasang dan yang aksesnya diberikan pemilik. Lihat [docs/GITHUB_SETUP.md](docs/GITHUB_SETUP.md).
- **Rate limit.** Registrasi, permintaan reset password, dan pembuatan ringkasan AI dibatasi per pengguna atau per alamat.

## Untuk kontributor

- Jangan pernah meng-commit `.env`, file `.pem` GitHub App, API key, atau token. Bila terlanjur, cabut (*rotate*) rahasia tersebut. Menghapus commit saja tidak cukup.
- Perubahan pada `worker/policy.mjs`, `app/Services/InteractiveRepairSandbox.php`, otorisasi route, atau penyimpanan kredensial harus disertai test dan disebutkan di deskripsi pull request.
- Ikuti alur di [CONTRIBUTING.md](CONTRIBUTING.md).
