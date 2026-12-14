# TRACE Agentic Desktop

Klien desktop (*thin client* berbasis Electron) untuk platform QA otonom **TRACE Agentic**. Aplikasi ini menampilkan antarmuka web TRACE Agentic yang sudah berjalan tanpa membundel PHP, SQLite, Docker, maupun worker Playwright.

Build produksi dikunci ke server produksi **`https://trace-agentic.southeastasia.cloudapp.azure.com`**.

---

## Prasyarat

- **Sistem operasi target utama:** Windows 10 / Windows 11 (x64).
- **Untuk pengembangan & build:**
  - Node.js 22+ dan npm 10+
  - Koneksi internet saat memasang dependensi (`npm install`) dan mengunduh alat pengemasan `electron-builder` (NSIS).
- **Untuk penggunaan aplikasi:**
  - Koneksi jaringan ke server produksi **TRACE Agentic** (`https://trace-agentic.southeastasia.cloudapp.azure.com`).

---

## Cara Menjalankan (Pengembangan)

Masuk ke folder `desktop/`:

```bash
cd desktop
npm install
npm start
```

> **Catatan lingkungan IDE:** Jika menjalankan `npm start` dari terminal terintegrasi di editor berbasis Electron (mis. VS Code) yang menyetel variabel lingkungan `ELECTRON_RUN_AS_NODE=1`, hapus variabel tersebut terlebih dahulu agar Electron tidak berjalan sebagai Node.js biasa:
>
> - PowerShell: `Remove-Item Env:ELECTRON_RUN_AS_NODE -ErrorAction SilentlyContinue; npm start`
> - CMD: `set ELECTRON_RUN_AS_NODE= && npm start`

---

## Konfigurasi Server untuk Developer

Pada build produksi (`app.isPackaged === true`), alamat server **terkunci** pada `src/main/server-url.js` (`https://trace-agentic.southeastasia.cloudapp.azure.com`) dan seluruh variabel lingkungan maupun berkas konfigurasi lama diabaikan.

Hanya saat aplikasi dijalankan dari sumber secara belum dikemas (`app.isPackaged === false`), developer dapat mengarahkan klien ke server lokal atau staging menggunakan variabel lingkungan **`TRACE_SERVER_URL`**:

```powershell
# PowerShell (mode pengembangan saja)
$env:TRACE_SERVER_URL = "http://127.0.0.1:8000"
npm start
```

### Aturan Validasi Alamat & OAuth GitHub
- Hanya skema **`https://`** yang diterima untuk host jarak jauh; skema **`http://`** hanya diizinkan untuk **`localhost`** dan **`127.0.0.1`**.
- **Penting:** Alamat server yang digunakan **harus sama persis dengan nilai `APP_URL` pada server Laravel**, karena URL *callback* OAuth GitHub (`/settings/github/callback`) dibentuk oleh server dari nilai `APP_URL` tersebut.

---

## Cara Build Installer (Windows x64)

1. *(Opsional)* Jika `public/favicon.svg` berubah dan Anda ingin memperbarui ikon aplikasi (`build/icon.ico`, `build/icon.png`, `assets/icon.png`):

   ```bash
   npm run build:icons
   ```

2. Bangun installer NSIS dan versi portable untuk Windows x64:

   ```bash
   npm run dist:win
   ```

Hasil build tersimpan di `desktop/dist/`:
- `TRACE-Agentic-Setup-<versi>-x64.exe` (installer NSIS)
- `TRACE-Agentic-Portable-<versi>-x64.exe` (aplikasi portable tanpa instalasi)
- `latest.yml` dan `.blockmap` (metadata & unduhan diferensial untuk auto-update)
- `win-unpacked/` (hasil ekstraksi siap jalan)

> **Catatan macOS dan Linux:** Konfigurasi `mac` (`dmg`, `zip`) dan `linux` (`AppImage`, `deb`) tersedia di `desktop/package.json`, namun **belum diuji** pada perangkat macOS/Linux.

### Merilis Versi Baru

Rilis baru dibuat dengan mendorong tag `v<versi>` (mis. `v1.1.1`) yang sesuai dengan `version` di `desktop/package.json`. Workflow **Desktop Release** (`.github/workflows/desktop-release.yml`) akan membangun installer Windows dan mengunggahnya ke **draft GitHub Release**; draft tersebut harus diperiksa dan dipublikasikan manual agar diterima oleh auto-update.

Panduan lengkap langkah rilis, verifikasi update, rollback, dan troubleshooting ada di **[`RELEASE.md`](./RELEASE.md)**.

---

## Fitur Keamanan

- `nodeIntegration: false`, `contextIsolation: true`, `sandbox: true`, dan `webSecurity: true` aktif pada seluruh jendela.
- Halaman remote **tidak memiliki** `preload` maupun akses ke IPC / API Node.js. Skrip preload (`src/preload/local-preload.js`) hanya dimuat untuk halaman lokal (`error.html` dan `about.html`) dengan validasi pengirim IPC di proses utama.
- Mode pengembangan ditentukan **hanya** dari `app.isPackaged`. Build produksi terkunci ke `https://trace-agentic.southeastasia.cloudapp.azure.com`, menonaktifkan DevTools, dan menolak argumen *remote debugging* (`--remote-debugging-port`, `--remote-debugging-pipe`, `--remote-allow-origins`, `--inspect`, `--inspect-brk`).
- **Electron Fuses** pada build produksi (`electronFuses` di `package.json`):
  - `runAsNode: false` (mematikan `ELECTRON_RUN_AS_NODE`)
  - `enableNodeCliInspectArguments: false` (mematikan argumen `--inspect`)
  - `enableNodeOptionsEnvironmentVariable: false` (mematikan `NODE_OPTIONS`)
  - `enableEmbeddedAsarIntegrityValidation: true` dan `onlyLoadAppFromAsar: true` (memastikan aplikasi hanya dimuat dari `app.asar` yang terverifikasi integritasnya).
- Sesi persisten tunggal (`persist:trace-agentic`) dipakai bersama antara jendela utama, jendela anak bukti screenshot (`target="_blank"` ke origin server), dan alur OAuth GitHub (`POST /settings/github/connect` → `github.com` → `/settings/github/callback`).
- Tautan eksternal lain (repositori, situs target, referensi, pemasangan GitHub App) dibuka di browser bawaan sistem (dibatasi hanya untuk skema `http:` dan `https:`).
- Semua permintaan izin browser ditolak, kecuali penulisan clipboard (`clipboard-sanitized-write`) dari origin server produksi (atau origin `TRACE_SERVER_URL` pada mode pengembangan).
- Error sertifikat TLS tidak pernah diabaikan; kegagalan jaringan/DNS/timeout/sertifikat menampilkan halaman error lokal berbahasa Indonesia dengan tombol **Coba lagi**.

---

## Pembaruan Otomatis (Auto-Update)

Build **installer NSIS Windows** yang sudah terpasang memeriksa pembaruan ke GitHub Releases secara otomatis ±6 detik setelah aplikasi dibuka dan setiap 4 jam. Pengguna juga dapat memeriksa manual lewat jendela **Tentang → Cek Pembaruan**.

- Pembaruan diunduh di latar belakang, diverifikasi SHA-512 terhadap `latest.yml`, lalu pengguna diminta memilih **Restart sekarang** atau **Nanti** (dipasang saat aplikasi ditutup normal).
- Kegagalan cek/unduh pembaruan tidak pernah memblokir tampilan web; statusnya hanya ditampilkan di jendela Tentang.
- Hanya aktif pada build terkemas Windows (`app.isPackaged === true`). Mode pengembangan, build **portable**, macOS, dan Linux tidak memakai auto-update; lihat batasan di bawah.
- Detail alur rilis dan pengelolaan versi ada di [`RELEASE.md`](./RELEASE.md).

## Pengujian Otomatis

```bash
# Unit test (validasi URL & penguncian produksi, aturan navigasi & OAuth, izin, pemetaan error, penolakan argumen debug, kebijakan auto-update)
npm test

# Uji end-to-end Electron menggunakan Playwright + server mock lokal (via TRACE_SERVER_URL pada mode belum dikemas)
npm run test:e2e
```

---

## Batasan yang Diketahui

1. **Memerlukan koneksi ke server:** Aplikasi ini adalah *thin client* dan tidak dapat berjalan secara offline penuh; backend Laravel, queue worker, Playwright worker, SQLite, dan sandbox Docker tetap berjalan di sisi server.
2. **Peringatan SmartScreen di Windows:** Karena installer dan executable belum ditandatangani dengan sertifikat *code signing* komersial, Windows Defender SmartScreen akan menampilkan peringatan pengembang tidak dikenal saat pertama kali dijalankan (termasuk saat installer pembaruan dijalankan). Auto-update tetap berfungsi tanpa sertifikat; lihat [`RELEASE.md`](./RELEASE.md) untuk langkah menambahkan code signing.
3. **Auto-update hanya untuk installer NSIS Windows:** Build **portable** tidak mendukung pembaruan otomatis dan harus diperbarui manual. Pengguna versi **v1.0.0** juga perlu memasang installer **v1.1.0 atau lebih baru secara manual satu kali** karena v1.0.0 belum memiliki kode updater.
4. **Passkey & Login Pihak Ketiga GitHub:** Autentikasi GitHub menggunakan kata sandi dan 2FA standar berjalan di dalam webview, namun metode **passkey (WebAuthn)** atau pengalihan login pihak ketiga (*external SSO*) di GitHub mungkin tidak didukung di dalam webview Electron.
5. **Target macOS & Linux belum diuji:** Hanya target Windows 10/11 x64 yang dibangun dan diverifikasi.
