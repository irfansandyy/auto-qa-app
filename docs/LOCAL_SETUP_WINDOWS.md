# Menjalankan TRACE di Windows

Panduan ini menyiapkan TRACE untuk pengembangan lokal di Windows 10/11 dengan PowerShell, dari clone repositori sampai menjalankan pengujian pertama. Untuk penjelasan setiap variabel `.env`, lihat [ENV_REFERENCE.md](ENV_REFERENCE.md). Jika ada langkah yang gagal, lihat [TROUBLESHOOTING.md](TROUBLESHOOTING.md).

Semua perintah dijalankan di **PowerShell** dari folder root proyek, kecuali disebutkan lain.

---

## 1. Perangkat yang dibutuhkan

| Perangkat | Versi | Wajib? | Cek dengan |
|---|---|---|---|
| Git | terbaru | Ya | `git --version` |
| PHP | 8.3 atau lebih baru | Ya | `php -v` |
| Composer | 2.x | Ya | `composer --version` |
| Node.js | 22 atau lebih baru | Ya | `node -v` |
| Model AI | API key Gemini, atau Ollama | Ya, salah satu | lihat [langkah 5](#5-sambungkan-model-ai) |
| cloudflared | terbaru | Untuk menguji website di laptop sendiri | `cloudflared --version` |
| Docker Desktop | terbaru | Hanya untuk mode **QA and repair** | `docker info` |

### Ekstensi PHP

Pastikan ekstensi berikut aktif. Jalankan `php -m` dan cari namanya di daftar:

`curl`, `fileinfo`, `mbstring`, `openssl`, `pdo_sqlite`, `sqlite3`

Jika ada yang belum muncul, buka `php.ini` (lokasinya terlihat di `php --ini`), lalu hapus tanda `;` di depan baris yang sesuai, misalnya:

```ini
extension=curl
extension=fileinfo
extension=mbstring
extension=openssl
extension=pdo_sqlite
extension=sqlite3
```

### Memasang cloudflared (opsional)

```powershell
winget install --id Cloudflare.cloudflared
```

Tutup lalu buka kembali PowerShell agar perintah `cloudflared` dikenali.

---

## 2. Ambil kode

```powershell
git clone https://github.com/irfansandyy/auto-qa-app.git
cd auto-qa-app
```

---

## 3. Pasang dependensi dan siapkan database

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File database\database.sqlite
php artisan migrate
npm ci
npm run build
```

Lalu pasang dependensi browser worker beserta Chromium:

```powershell
cd worker
npm ci
npx playwright install chromium
cd ..
```

> Jika `.env` sudah ada (misalnya saat memperbarui proyek), **jangan** jalankan `Copy-Item` dan `key:generate` lagi. `APP_KEY` yang baru membuat data terenkripsi lama tidak bisa dibaca.

---

## 4. Isi `.env`

Buka `.env` di editor, lalu ubah bagian berikut.

### `APP_URL`

`.env.example` berisi domain production. Untuk lokal:

```dotenv
APP_URL=http://127.0.0.1:8000
```

### `BROWSER_WORKER_TOKEN`

Token ini wajib dan minimal 24 karakter. Buat token acak di PowerShell:

```powershell
-join ((1..48) | ForEach-Object { '{0:x}' -f (Get-Random -Maximum 16) })
```

Perintah itu mencetak 48 karakter heksadesimal, misalnya `3f9c0a...`. **Salin hasilnya**, lalu tempel ke `.env`:

```dotenv
BROWSER_WORKER_TOKEN=3f9c0a...
```

> Kesalahan yang sering terjadi: menempel **perintahnya** ke `.env`. Karena perintah itu mengandung spasi, Laravel gagal membaca seluruh file dengan pesan `The environment file is invalid!`.

---

## 5. Sambungkan model AI

Pilih salah satu.

### Opsi A: Google Gemini (disarankan)

1. Buat API key gratis di [Google AI Studio](https://aistudio.google.com/apikey).
2. Tambahkan ke `.env`:

   ```dotenv
   GEMINI_API_KEY_1=key_anda
   ```

   Key tambahan dari akun Google lain bisa diisi di `GEMINI_API_KEY_2` dan `GEMINI_API_KEY_3` untuk memperbesar kuota.
3. Setelah aplikasi berjalan, buka **Pengaturan → Koneksi model** dan pilih **Google AI Studio (dikelola server)**. Akun baru memakai penyedia ini secara bawaan.

Jangan menempel API key di chat, issue, atau commit.

### Opsi B: Ollama (offline)

1. Pasang Ollama dari [ollama.com/download](https://ollama.com/download).
2. Unduh dan jalankan model:

   ```powershell
   ollama pull qwen3:1.7b
   ollama serve
   ```

3. Pastikan `.env` berisi:

   ```dotenv
   MODEL_URL=http://127.0.0.1:11434/v1
   MODEL_NAME=qwen3:1.7b
   ```

4. Di **Pengaturan → Koneksi model**, pilih **Model server**.

Model kecil seperti `qwen3:1.7b` berjalan di CPU, tetapi lebih lambat dan lebih sering melewatkan bug dibanding Gemini.

---

## 6. Jalankan aplikasi

TRACE membutuhkan **tiga proses** yang berjalan bersamaan. Buka tiga jendela PowerShell di folder proyek.

**Terminal 1: browser worker**

```powershell
cd worker
npm start
```

Tunggu sampai muncul `Private Auto QA browser worker ready on 127.0.0.1:3001.`

**Terminal 2: web server**

```powershell
php artisan serve --host=127.0.0.1 --port=8000
```

**Terminal 3: queue worker**

```powershell
php artisan queue:work --timeout=3600 --tries=0 --sleep=1
```

`--timeout=3600` disamakan dengan batas waktu job QA (60 menit). Nilai yang lebih kecil membuat run panjang dihentikan di tengah jalan.

**Opsional, terminal 4: antrean email.** Hanya dibutuhkan untuk fitur lupa kata sandi:

```powershell
php artisan queue:work --queue=mail --tries=1 --timeout=30
```

Dengan `MAIL_MAILER=log`, kode reset tidak dikirim ke email; kodenya tertulis di `storage/logs/laravel.log`.

Hentikan setiap proses dengan **Ctrl+C**.

---

## 7. Buat akun

Buka [http://127.0.0.1:8000](http://127.0.0.1:8000) dan daftar. Akun pertama otomatis menjadi **admin**; akun berikutnya menjadi **operator**.

Jika database Anda dibuat sebelum fitur role ditambahkan, akun lama belum punya role. Tetapkan sekali secara manual:

```powershell
php artisan user:role email-anda@contoh.com admin
```

---

## 8. Uji website pertama

### Website online

Buat proyek baru, isi **Website URL** dengan alamat publik website, kosongkan **GitHub repository**, lalu jalankan run dengan mode **Checks only**.

### Website di laptop sendiri

Website lokal diuji melalui Cloudflare quick tunnel:

1. Jalankan website Anda, misalnya di port 8080.
2. Di terminal lain:

   ```powershell
   cloudflared tunnel --url http://localhost:8080
   ```

3. Salin URL `https://<nama-acak>.trycloudflare.com` yang dicetak `cloudflared`.
4. Di form proyek, pilih **Website Lokal (Cloudflare Tunnel)** dan tempel URL tersebut.

Biarkan `cloudflared` tetap berjalan selama pengujian. URL quick tunnel berubah setiap kali `cloudflared` dijalankan ulang; perbarui proyek dengan URL baru sebelum memulai run lagi.

### Mengisi tujuan pengujian

Hasil pengujian lebih tepat bila perilaku yang diharapkan ditulis spesifik. Contoh untuk toko online:

> Pengunjung bisa mencari produk, menambah produk ke keranjang, dan checkout. Pencarian tanpa hasil menampilkan pesan kosong, bukan error. Total keranjang sama dengan jumlah harga × kuantitas semua produk. Checkout dengan nama dan alamat menampilkan halaman konfirmasi.

---

## 9. Memperbarui proyek setelah `git pull`

```powershell
git pull --ff-only
composer install
php artisan migrate
npm ci
npm run build
```

Jika `worker/package.json` ikut berubah, jalankan juga `npm ci` di folder `worker`. Bandingkan `.env.example` dengan `.env` Anda untuk melihat variabel baru:

```powershell
git diff HEAD@{1} HEAD -- .env.example
```

Setelah itu restart ketiga proses.

---

## 10. Menjalankan test

```powershell
php artisan test
```

Seluruh test lulus di Windows. Beberapa test sengaja dilewati (*skipped*) karena membutuhkan fitur yang tidak tersedia di Windows, misalnya path sandbox gaya POSIX dan pembuatan symlink tanpa Developer Mode.

Untuk memeriksa gaya kode sebelum membuat pull request:

```powershell
vendor\bin\pint --test
```

---

## 11. Ringkasan port

| Port | Proses |
|---|---|
| `8000` | Web server Laravel |
| `3001` | Browser worker |
| `11434` | Ollama (jika dipakai) |
| `8081` | Origin preview perbaikan (mode QA and repair) |

Cek port yang sedang dipakai:

```powershell
Get-NetTCPConnection -State Listen -LocalPort 8000,3001 -ErrorAction SilentlyContinue
```
