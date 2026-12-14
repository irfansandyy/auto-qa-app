# Pemecahan Masalah

Kumpulan masalah yang sering muncul saat menyiapkan dan menjalankan TRACE, beserta penyebab dan cara mengatasinya. Untuk masalah dari sisi pengguna aplikasi (GitHub App, izin repositori), lihat juga bagian *Pemecahan Masalah Umum* di [README](../README.md).

Sebelum mencari di bawah, periksa tiga hal ini karena paling sering menjadi penyebab:

1. Ketiga proses berjalan: **browser worker** (`npm start` di `worker/`), **web server** (`php artisan serve`), dan **queue worker** (`php artisan queue:work`).
2. Proses-proses itu sudah **di-restart** setelah `.env` diubah.
3. Log terakhir di `storage/logs/laravel.log` dan di terminal setiap proses.

Daftar isi:

- [Instalasi dan `.env`](#instalasi-dan-env)
- [Browser worker](#browser-worker)
- [Queue dan run QA](#queue-dan-run-qa)
- [Model AI](#model-ai)
- [Website lokal dan tunnel](#website-lokal-dan-tunnel)
- [Akun, role, dan email](#akun-role-dan-email)
- [GitHub dan perbaikan otomatis](#github-dan-perbaikan-otomatis)
- [Test dan pengembangan](#test-dan-pengembangan)

---

## Instalasi dan `.env`

### `.env` gagal dibaca (`Failed to parse dotenv file`)

**Gejala**

```text
The environment file is invalid!
Failed to parse dotenv file. Encountered unexpected whitespace at [...]
```

**Penyebab.** Ada nilai yang mengandung spasi tanpa tanda kutip. Kasus paling umum: yang ditempel ke `BROWSER_WORKER_TOKEN` adalah perintah pembuat token, bukan hasilnya, misalnya:

```dotenv
BROWSER_WORKER_TOKEN=-join ((1..48) | % { '{0:x}' -f (Get-Random -Max 16) })
```

**Solusi.** Jalankan perintahnya di terminal, lalu tempel **hasilnya**:

```powershell
-join ((1..48) | ForEach-Object { '{0:x}' -f (Get-Random -Maximum 16) })
```

```dotenv
BROWSER_WORKER_TOKEN=3f9c0a1b...
```

Untuk nilai lain yang memang mengandung spasi, beri tanda kutip: `APP_NAME="TRACE Agentic"`.

### Perubahan `.env` tidak berpengaruh

**Penyebab.** Proses yang berjalan masih memakai nilai lama, atau konfigurasi Laravel pernah di-cache.

**Solusi.**

```powershell
php artisan config:clear
```

Lalu restart browser worker, web server, dan queue worker.

### `Vite manifest not found at: public/build/manifest.json`

**Penyebab.** Aset frontend belum dibangun.

**Solusi.**

```powershell
npm ci
npm run build
```

Jalankan ulang `npm run build` setiap kali file di `resources/css` atau `resources/js` berubah, termasuk setelah `git pull`.

### Error database atau tabel tidak ditemukan

**Gejala.** `no such table: ...` atau `Database file at path [...] does not exist`.

**Solusi.**

```powershell
New-Item -ItemType File database\database.sqlite   # jika file belum ada
php artisan migrate
```

Setelah `git pull`, selalu jalankan `php artisan migrate` untuk menerapkan migrasi baru.

### Ekstensi PHP belum aktif

**Gejala.** `could not find driver` (SQLite), `Call to undefined function curl_init()`, atau error terkait `mbstring`/`openssl`.

**Solusi.** Aktifkan ekstensi yang dibutuhkan di `php.ini`: `curl`, `fileinfo`, `mbstring`, `openssl`, `pdo_sqlite`, `sqlite3`. Lihat [LOCAL_SETUP_WINDOWS.md](LOCAL_SETUP_WINDOWS.md#ekstensi-php).

---

## Browser worker

### Worker tidak mau berjalan: token kurang dari 24 karakter

**Gejala**

```text
BROWSER_WORKER_TOKEN must be configured with at least 24 characters.
```

**Solusi.** Isi `BROWSER_WORKER_TOKEN` di `.env` root proyek dengan string acak minimal 24 karakter (lihat [bagian `.env` di atas](#env-gagal-dibaca-failed-to-parse-dotenv-file)). Worker membaca `.env` yang sama dengan Laravel, bukan file di folder `worker/`.

### Worker menolak alamat host

**Gejala**

```text
The private browser worker must listen on a loopback address.
```

**Penyebab.** `BROWSER_WORKER_HOST` diisi selain `127.0.0.1` atau `::1`. Worker sengaja hanya bisa diakses dari mesin yang sama.

**Solusi.** Kembalikan ke `BROWSER_WORKER_HOST=127.0.0.1`.

### Dashboard menampilkan "Atur worker browser sebelum memulai pengujian"

(Bahasa Inggris: *Set up the browser worker before starting a run.*)

**Penyebab.** Laravel tidak bisa menghubungi worker, atau Chromium belum terpasang.

**Solusi.**

1. Pastikan worker berjalan dan mencetak `Private Auto QA browser worker ready on 127.0.0.1:3001.`
2. Pastikan `BROWSER_WORKER_URL` di `.env` cocok dengan host dan port worker.
3. Pasang Chromium jika belum:

   ```powershell
   cd worker
   npx playwright install chromium
   ```

4. Jika memakai `PLAYWRIGHT_BROWSERS_PATH`, nilainya harus sama saat instalasi dan saat worker berjalan.

### Port 3001 sudah dipakai

**Gejala.** Worker berhenti dengan `EADDRINUSE`.

**Solusi.** Hentikan proses lama yang masih memakai port itu:

```powershell
Get-NetTCPConnection -State Listen -LocalPort 3001 | Select-Object OwningProcess
Stop-Process -Id <OwningProcess>
```

Atau pindahkan worker ke port lain dengan mengubah `BROWSER_WORKER_PORT` **dan** `BROWSER_WORKER_URL`.

---

## Queue dan run QA

### Run tertahan di status menunggu

**Penyebab.** Queue worker tidak berjalan. Run QA dieksekusi sebagai job antrean; tanpa `queue:work`, job tidak pernah diambil.

**Solusi.** Jalankan di terminal terpisah:

```powershell
php artisan queue:work --timeout=3600 --tries=0 --sleep=1
```

### Run berhenti di tengah jalan

**Penyebab.** Nilai `--timeout` pada `queue:work` lebih kecil dari batas waktu job QA (3600 detik). Queue worker mematikan job yang melewati batasnya.

**Solusi.** Pakai `--timeout=3600`, sama seperti konfigurasi production di [`compose.yml`](../compose.yml). Pastikan juga `DB_QUEUE_RETRY_AFTER` lebih besar dari nilai itu (bawaan `3720`).

### Kode baru tidak terpakai oleh run

**Penyebab.** `queue:work` memuat kode sekali saat mulai, jadi perubahan kode atau `.env` tidak terbaca sampai proses di-restart.

**Solusi.** Hentikan queue worker dengan Ctrl+C lalu jalankan lagi setiap selesai `git pull` atau mengubah `.env`.

---

## Model AI

### "Koneksi model yang dikelola server mencapai batas atau tidak tersedia"

(Bahasa Inggris: *The managed model connections are at their limits or unavailable.*)

**Penyebab.** Semua model dan API key Gemini yang dikonfigurasi sudah mencapai kuota, atau belum ada API key yang diisi, dan cadangan Senopati juga tidak tersedia.

**Solusi.**

- Pastikan minimal `GEMINI_API_KEY_1` terisi, lalu restart proses.
- Tambahkan key dari akun Google lain di `GEMINI_API_KEY_2` dan `GEMINI_API_KEY_3`.
- Tunggu kuota harian pulih, atau isi `SENOPATI_API_KEY` sebagai cadangan.
- Pilih penyedia lain di **Pengaturan → Koneksi model**.

### "Atur model yang mendukung pemanggilan fungsi untuk membuat usulan perbaikan"

(Bahasa Inggris: *Configure a model that supports native function calling to propose a repair.*)

**Penyebab.** Mode perbaikan dipilih, tetapi koneksi model pengguna belum siap: API key kosong, penyedia belum dipilih, atau model tidak mendukung *function calling*.

**Solusi.** Buka **Pengaturan → Koneksi model**, pilih penyedia, isi model dan API key bila diminta, lalu simpan.

### Langkah browser gagal padahal API key Gemini benar

**Penyebab.** Giliran model yang memakai alat browser dijalankan melalui browser worker (`/internal/gemini-turn`). Jika worker mati, langkah itu ikut gagal.

**Solusi.** Pastikan browser worker berjalan. Jika `GEMINI_BASE_URL` atau `GEMINI_PROXY_URL` dipakai, restart worker setelah mengubahnya karena worker juga membaca kedua variabel itu.

### Google menolak dengan `User location is not supported`

**Penyebab.** Server berada di wilayah yang tidak dilayani Google AI Studio.

**Solusi.** Isi `GEMINI_PROXY_URL` dengan proxy keluar di wilayah yang didukung, atau `GEMINI_BASE_URL` dengan gateway resmi seperti Cloudflare AI Gateway.

### Ollama tidak tersambung

**Solusi.**

1. Pastikan `ollama serve` berjalan dan model sudah diunduh (`ollama pull qwen3:1.7b`).
2. Pastikan `MODEL_URL=http://127.0.0.1:11434/v1` tanpa spasi di awal nilai.
3. Pilih **Model server** di **Pengaturan → Koneksi model**.

### Run sangat lambat

**Penyebab.** `GEMINI_TOOL_PACE_MS` (bawaan `12000`) menambahkan jeda 12 detik antar-langkah alat untuk menjaga batas permintaan per menit. Mode *extended* juga memakai lebih banyak langkah.

**Solusi.** Turunkan `GEMINI_TOOL_PACE_MS` bila kuota Anda besar, atau pilih kedalaman tinjauan *standard*. Jeda yang terlalu kecil membuat kuota cepat habis.

---

## Website lokal dan tunnel

### URL localhost ditolak di form proyek

**Gejala**

```text
Gunakan URL https://*.trycloudflare.com yang dihasilkan Cloudflare Tunnel.
Direct localhost dan provider tunnel lain tidak didukung.
```

**Penyebab.** Website lokal sekarang wajib diuji melalui Cloudflare quick tunnel. URL `http://localhost:...` dan tunnel lain seperti ngrok tidak diterima.

**Solusi.**

```powershell
cloudflared tunnel --url http://localhost:8080
```

Tempel URL `https://<nama-acak>.trycloudflare.com` yang dicetak ke form proyek.

### "URL tunnel tidak dapat dijangkau"

**Penyebab.** Proses `cloudflared` atau website lokal sudah berhenti, atau URL tunnel sudah berganti.

**Solusi.** Pastikan website dan `cloudflared` masih berjalan. URL quick tunnel berubah setiap kali `cloudflared` dijalankan ulang, jadi perbarui URL di proyek sebelum memulai run lagi.

### Proyek lama menampilkan peringatan mode direct localhost

**Penyebab.** Proyek dibuat dengan mode direct localhost lama yang sudah tidak tersedia.

**Solusi.** Edit proyek, jalankan Cloudflare Tunnel, tempel URL `https://` yang dihasilkan, lalu simpan untuk memigrasikan proyek.

### Origin localhost belum diizinkan

**Gejala.** *Belum ada origin localhost yang diizinkan di server ini.*

**Penyebab.** Muncul pada mode direct localhost lama atau origin preview perbaikan.

**Solusi.** Tambahkan origin persis (skema, host, dan port) ke `AUTOQA_LOCAL_TARGETS`, misalnya `http://127.0.0.1:8081`, lalu restart worker dan queue. `localhost` dan `127.0.0.1` dianggap origin yang berbeda. Untuk pengembangan lokal saja, `AUTOQA_ALLOW_LOOPBACK_LOCALHOST=true` mengizinkan semua port loopback.

---

## Akun, role, dan email

### Halaman admin mengembalikan 403

**Penyebab.** Akun belum punya role `admin`. Akun yang dibuat sebelum fitur role ditambahkan tidak otomatis diberi role oleh migrasi.

**Solusi.** Jalankan di mesin tempat database berada:

```powershell
php artisan user:role email-anda@contoh.com admin
```

Role disimpan di database, jadi perintah ini perlu dijalankan terpisah di setiap lingkungan (laptop, server production).

### Halaman daftar akun mengembalikan 404

**Penyebab.** `AUTH_REGISTRATION_ENABLED=false`.

**Solusi.** Ubah ke `true` dan restart web server, atau buat akun lewat terminal:

```powershell
php artisan autoqa:create-operator
```

Akun yang dibuat dengan perintah ini mendapat role `operator`.

### Kode reset kata sandi tidak datang

**Penyebab.** Email dikirim melalui antrean `mail`, yang tidak diproses oleh `queue:work` biasa. Selain itu, dengan `MAIL_MAILER=log` email tidak benar-benar dikirim.

**Solusi.**

1. Jalankan worker untuk antrean email:

   ```powershell
   php artisan queue:work --queue=mail --tries=1 --timeout=30
   ```

2. Dengan `MAIL_MAILER=log`, ambil kodenya dari `storage/logs/laravel.log`.
3. Untuk mengirim email sungguhan, isi pengaturan `MAIL_*` dengan server SMTP dan ubah `MAIL_MAILER=smtp`.

---

## GitHub dan perbaikan otomatis

### Opsi "QA and repair" tidak bisa dipakai

**Penyebab.** Mode ini membutuhkan GitHub App yang terpasang di repositori target dan model yang mendukung *function calling*. Verifikasi perbaikan juga membutuhkan sandbox, yang secara bawaan berjalan di Docker (`AUTOQA_SANDBOX_MODE=docker`).

**Solusi.** Ikuti [GITHUB_SETUP.md](GITHUB_SETUP.md) dan [REPAIR_RUNNER.md](REPAIR_RUNNER.md). Sampai semuanya siap, gunakan **Checks only**.

### "Akun TRACE Anda belum memiliki akses ke repositori ini"

**Solusi.** Hubungkan akun GitHub di **Pengaturan**, pasang GitHub App pada repositori, lalu setujui izin yang diminta. Pastikan repositori dipilih di halaman instalasi App.

### Docker tidak tersambung

**Gejala**

```text
failed to connect to the docker API at npipe:////./pipe/dockerDesktopLinuxEngine
```

**Penyebab.** Docker Desktop belum dijalankan.

**Solusi.** Buka Docker Desktop dan tunggu sampai statusnya *running*, lalu cek dengan `docker info`. Jika Docker memang tidak dipakai, set `AUTOQA_SANDBOX_MODE=disabled`.

---

## Test dan pengembangan

### Test gagal karena konfigurasi lokal

**Solusi.** Bersihkan cache konfigurasi lalu jalankan ulang:

```powershell
php artisan config:clear
php artisan test
```

Atau gunakan `composer test`, yang menjalankan kedua perintah itu.

### Beberapa test dilewati (*skipped*) di Windows

Ini normal. Beberapa test membutuhkan fitur yang tidak tersedia di Windows:

- `sandbox_workspace_root` hanya menerima path absolut gaya POSIX (diawali `/`).
- Membuat symlink di Windows membutuhkan Developer Mode atau hak administrator.

Test tersebut tetap dijalankan di CI (Linux).

### Pint menolak gaya kode

```powershell
vendor\bin\pint --test      # cek saja
vendor\bin\pint path\ke\file.php   # rapikan file tertentu
```

Rapikan hanya file yang Anda ubah agar pull request tidak berisi perubahan format di file lain.
