# Panduan Rilis & Auto-Update Desktop

Dokumen ini menjelaskan cara merilis versi baru aplikasi desktop TRACE Agentic ke GitHub Releases dan bagaimana pembaruan otomatis (*auto-update*) bekerja.

---

## Ringkasan Cara Kerja

1. `electron-builder` membangun installer NSIS Windows beserta berkas metadata **`latest.yml`** dan **`.blockmap`** (untuk unduhan diferensial).
2. Saat build dipublikasikan (`--publish always`), aset diunggah ke **GitHub Releases** sebagai **draft** (`releaseType: "draft"` di `desktop/package.json`).
3. Setelah draft diperiksa dan **dipublikasikan** secara manual, aplikasi yang sudah terpasang (`v1.1.0` ke atas) akan:
   - memeriksa pembaruan ±6 detik setelah aplikasi dibuka dan setiap 4 jam,
   - memeriksa manual lewat **Tentang → Cek Pembaruan** di jendela Tentang,
   - mengunduh installer di latar belakang,
   - memverifikasi SHA-512 dari `latest.yml`,
   - menampilkan dialog **"Restart sekarang" / "Nanti"** setelah unduhan selesai,
   - memasang pembaruan saat pengguna memilih **Restart sekarang** atau saat aplikasi ditutup normal (**Nanti**).

**Penting:** draft release tidak terlihat oleh `electron-updater`. Pembaruan baru diterima pengguna setelah release dipublikasikan.

---

## Cakupan Auto-Update

| Build / Platform | Auto-update |
|---|---|
| Installer NSIS Windows (`TRACE-Agentic-Setup-*.exe`), `app.isPackaged === true` | Ya |
| Portable Windows (`TRACE-Agentic-Portable-*.exe`) | Tidak — perbarui manual |
| Mode pengembangan (`npm start`) | Tidak — dinonaktifkan |
| macOS / Linux | Tidak — belum diuji |

Pengguna yang masih memasang **v1.0.0** harus memasang installer **v1.1.0 atau lebih baru secara manual satu kali**, karena v1.0.0 belum memiliki kode updater. Setelah itu pembaruan berikutnya berjalan otomatis.

---

## File Terkait

| File | Peran |
|---|---|
| `desktop/package.json` | Versi aplikasi, `dependencies.electron-updater`, konfigurasi `build.publish` (GitHub Releases, `releaseType: draft`) |
| `desktop/src/main/updater.js` | Controller auto-update di proses main (jadwal cek, event, dialog restart) |
| `desktop/src/main/update-policy.js` | Aturan murni: kapan updater aktif, format status, pesan error |
| `desktop/src/main/main.js` | Inisialisasi updater + IPC `trace:get-update-status`, `trace:check-for-updates` (hanya untuk `about.html`) |
| `desktop/src/renderer/about.html`, `about.js` | Status pembaruan & tombol **Cek Pembaruan** di jendela Tentang |
| `desktop/src/preload/local-preload.js` | Bridge IPC untuk halaman lokal Tentang |
| `.github/workflows/desktop-release.yml` | CI build + publish draft release saat tag `v*` didorong |

---

## Prasyarat

- Repositori GitHub **publik** (`irfansandyy/auto-qa-app`) dengan GitHub Actions dan Releases aktif.
- Tag rilis mengikuti pola **`v<versi>`** dan nilainya harus sama persis dengan `version` di `desktop/package.json` (workflow akan gagal jika tidak cocok).
- Tidak perlu menambahkan secret baru: workflow memakai `secrets.GITHUB_TOKEN` bawaan dengan izin `contents: write` hanya pada job rilis.
- Untuk build/publish manual dari komputer lokal, siapkan **Personal Access Token** dengan izin `repo` (atau `public_repo`) dan set sebagai `GH_TOKEN`.

---

## Langkah Rilis (via GitHub Actions)

1. **Pastikan perubahan sudah di `main` dan tes lulus.**

   ```bash
   cd desktop
   npm ci
   npm test
   # opsional bila lingkungan mendukung Electron + display:
   npm run test:e2e
   ```

2. **Naikkan versi sesuai SemVer** (mis. `1.1.0` → `1.1.1` untuk perbaikan bug, `1.2.0` untuk fitur baru):

   ```bash
   cd desktop
   npm version 1.1.1 --no-git-tag-version
   ```

   Perintah ini memperbarui `desktop/package.json` dan `desktop/package-lock.json`.

3. **Commit perubahan versi ke `main`:**

   ```bash
   git add desktop/package.json desktop/package-lock.json
   git commit -m "chore(desktop): release v1.1.1"
   git push origin main
   ```

4. **Buat dan dorong tag:**

   ```bash
   git tag v1.1.1
   git push origin v1.1.1
   ```

   Tag `v*` akan memicu workflow **Desktop Release** (`.github/workflows/desktop-release.yml`) yang:
   - memverifikasi `v<versi>` cocok dengan `desktop/package.json`,
   - menjalankan `npm ci` dan `npm test`,
   - menjalankan `npm run dist:win -- --publish always`,
   - membuat **draft release** `v1.1.1` berisi aset rilis.

5. **Periksa dan publikasikan draft release di GitHub** (`Releases → Drafts → v1.1.1 → Edit`):

   Pastikan aset berikut ada:
   - `latest.yml` — metadata yang dibaca `electron-updater` (wajib ada)
   - `TRACE-Agentic-Setup-1.1.1-x64.exe` — installer NSIS (sumber auto-update)
   - `TRACE-Agentic-Setup-1.1.1-x64.exe.blockmap` — unduhan diferensial
   - `TRACE-Agentic-Portable-1.1.1-x64.exe` — opsional, unduhan manual (tidak ikut auto-update)

   Lengkapi catatan rilis, lalu klik **Publish release**. Setelah dipublikasikan, pengguna akan menerima pembaruan pada pengecekan berikutnya.

6. **Verifikasi update dari versi sebelumnya:**

   - Pasang installer versi lama (mis. `v1.1.0`) di Windows.
   - Buka aplikasi → tunggu pengecekan otomatis, atau buka **Tentang → Cek Pembaruan**.
   - Pastikan status berubah menjadi *Mengunduh...* lalu muncul dialog **Restart sekarang / Nanti**.
   - Pilih **Restart sekarang** → aplikasi terpasang ulang dan versi di jendela Tentang berubah menjadi `1.1.1`. Sesi login (`persist:trace-agentic`) tetap tersimpan.

---

## Alternatif: Build & Publish Manual dari Lokal (Windows)

Jika perlu rilis tanpa GitHub Actions:

```powershell
cd desktop
$env:GH_TOKEN = "<token dengan izin repo>"
npm ci
npm test
npm run dist:win -- --publish always
```

Lalu buka GitHub Releases, periksa draft, dan publikasikan seperti langkah 5 di atas.

Untuk build lokal tanpa publish (hanya menghasilkan berkas di `desktop/dist/`):

```powershell
npm run dist:win
```

---

## Aturan Versi & Tag

- Gunakan **SemVer** (`MAJOR.MINOR.PATCH`). `electron-updater` membandingkan versi secara numerik; versi rilis harus lebih tinggi dari versi terpasang.
- Tag harus `v<versi>` (contoh `v1.2.0`), sama dengan `desktop/package.json`. Jangan memakai prefix lain seperti `desktop-v...` karena `electron-builder` memakai konvensi `v${version}`.
- **Jangan pernah menggunakan ulang nomor versi/tag yang sudah dipublikasikan**, meskipun hanya mengganti aset. Klien yang sudah memasang versi tersebut menganggap dirinya sudah terbaru dan tidak akan mengunduh ulang; aset dengan nama sama juga bisa terkena cache. Selalu naikkan versi.
- Tag/versi yang masih berupa **draft** boleh dihapus dan dibuat ulang karena belum terlihat oleh pengguna.
- Jangan mengubah `appId` (`com.traceagentic.desktop`), `productName`, atau opsi `nsis.perMachine: false`; updater harus memasang ke lokasi dan folder `userData` yang sama agar sesi login tidak hilang.

---

## Rollback & Rilis Bermasalah

- **Belum dipublikasikan (masih draft):** hapus draft/aset bila perlu, perbaiki, lalu rilis dengan versi lebih tinggi atau ulangi build pada tag yang sama selama belum ada pengguna yang menerimanya. Jika tag sudah terlanjur didorong dan workflow gagal, perbaiki kode lalu naikkan versi dan buat tag baru (lebih aman daripada memindahkan tag).
- **Sudah dipublikasikan dan menemukan bug:** utamakan **fix-forward** — rilis versi lebih tinggi dengan perbaikan secepatnya.
- **Rilis terbaru rusak parah dan belum banyak pengguna mengunduh:** hapus/unpublish release tersebut (atau jadikan draft) sehingga rilis stabil sebelumnya dengan `latest.yml` kembali menjadi rilis terbaru yang dibaca updater. Klien yang sudah terlanjur memasang versi rusak tidak akan otomatis downgrade (`allowDowngrade = false`), jadi tetap siapkan rilis perbaikan dengan versi lebih tinggi.
- Jangan menghapus rilis stabil lama yang masih memiliki `latest.yml` sampai versi pengganti terbit dan terverifikasi.

---

## Code Signing (Opsional, Disarankan)

Saat ini installer belum ditandatangani, sehingga Windows SmartScreen menampilkan peringatan "pengembang tidak dikenal" setiap kali installer baru dijalankan (termasuk saat update). Auto-update tetap berfungsi tanpa sertifikat.

Jika sertifikat code signing tersedia:

1. Tambahkan secret `CSC_LINK` (base64/URL sertifikat `.pfx`) dan `CSC_KEY_PASSWORD` di GitHub Actions.
2. Tambahkan keduanya ke blok `env` step **Build and publish draft GitHub release** di `desktop-release.yml`.
3. `electron-builder` akan otomatis menandatangani installer dan executable sehingga peringatan SmartScreen berkurang.

---

## Keamanan

- Auto-update hanya aktif pada build terkemas Windows dan selalu memakai HTTPS ke GitHub Releases.
- `electron-updater` memverifikasi hash **SHA-512** installer terhadap `latest.yml` sebelum instalasi.
- Tidak ada token GitHub yang ditanam di aplikasi; `GITHUB_TOKEN` hanya tersedia di runner CI.
- Workflow memakai `permissions: {}` di level atas dan hanya memberikan `contents: write` pada job rilis, action dipin dengan commit SHA.
- Modul updater tidak dieksekusi di halaman remote; IPC pembaruan hanya menerima pengirim dari halaman lokal `about.html` yang tervalidasi.

---

## Troubleshooting

| Gejala | Penyebab & solusi |
|---|---|
| Status di Tentang: *"Pembaruan otomatis hanya tersedia pada aplikasi Windows yang sudah dipasang."* | Normal untuk `npm start`, build portable, macOS/Linux, atau build belum dikemas. |
| Cek pembaruan gagal / *"Informasi pembaruan belum tersedia"* | Release masih **draft**, `latest.yml` tidak terunggah, atau `build.publish` tidak cocok dengan repo. Publikasikan release dan cek asetnya. |
| Cek gagal dengan pesan koneksi internet | Pengguna offline, firewall/proxy memblokir GitHub, atau server GitHub sedang bermasalah. |
| Update terdeteksi tapi tidak langsung terpasang | Pengguna memilih **Nanti** atau belum restart. Update dipasang saat restart atau saat aplikasi ditutup normal (`autoInstallOnAppQuit`). |
| Workflow gagal di langkah verifikasi tag | Tag tidak sama dengan `version` di `desktop/package.json`. Naikkan versi di `package.json`, commit, buat tag yang sesuai. |
| Pengguna v1.0.0 tidak menerima update | v1.0.0 belum memiliki kode updater. Minta pengguna memasang installer v1.1.0+ secara manual satu kali. |
| Pengguna portable tidak menerima update | Build portable tidak mendukung `electron-updater`; arahkan untuk mengunduh installer manual. |
| SmartScreen muncul saat update | Installer belum ditandatangani. Lihat bagian Code Signing. |
