# Referensi Variabel Lingkungan (`.env`)

Dokumen ini menjelaskan setiap variabel di [`.env.example`](../.env.example) dan [`.env.production.example`](../.env.production.example): fungsinya, nilai bawaannya, dan kapan perlu diubah.

Aturan umum:

- **Jangan commit `.env`.** File ini berisi kunci rahasia. CI menolak repositori yang melacak `.env`, `.env.production`, atau `.env.backup`.
- **Nilai yang mengandung spasi harus diberi tanda kutip**, misalnya `APP_NAME="TRACE Agentic"`. Tanpa kutip, Laravel gagal membaca seluruh file (`Failed to parse dotenv file`).
- **Restart proses setelah mengubah `.env`.** Web server, queue worker, dan browser worker membaca `.env` saat mulai. Jika konfigurasi pernah di-cache, jalankan `php artisan config:clear`.
- **Browser worker membaca `.env` yang sama** dengan Laravel (`worker/runner.mjs` memuat `../.env`), jadi variabel `BROWSER_*` dan `AUTOQA_LOCAL_TARGETS` cukup ditulis sekali di root proyek.
- Kolom **Default** berisi nilai yang dipakai kode bila variabel tidak diisi, bukan nilai di `.env.example`.

Daftar isi:

1. [Aplikasi Laravel](#1-aplikasi-laravel)
2. [Database, sesi, cache, dan antrean](#2-database-sesi-cache-dan-antrean)
3. [Email](#3-email)
4. [Model AI](#4-model-ai)
5. [Pengujian browser dan agen QA](#5-pengujian-browser-dan-agen-qa)
6. [Browser worker](#6-browser-worker)
7. [Target localhost](#7-target-localhost)
8. [GitHub App](#8-github-app)
9. [Repair runner dan sandbox](#9-repair-runner-dan-sandbox)
10. [Variabel lanjutan yang tidak ada di `.env.example`](#10-variabel-lanjutan-yang-tidak-ada-di-envexample)
11. [Contoh konfigurasi](#11-contoh-konfigurasi)

---

## 1. Aplikasi Laravel

| Variabel | Default | Keterangan |
|---|---|---|
| `APP_NAME` | `TRACE` | Nama aplikasi, dipakai di judul halaman dan email. Beri tanda kutip bila mengandung spasi. |
| `APP_ENV` | `local` | `local` untuk pengembangan, `production` untuk server. |
| `APP_KEY` | kosong | Kunci enkripsi. Isi dengan `php artisan key:generate`. **Jangan diganti** pada instalasi yang sudah berjalan, karena data terenkripsi (misalnya API key model pengguna) tidak bisa dibaca lagi. |
| `APP_DEBUG` | `true` | Tampilkan detail error. Wajib `false` di production. |
| `APP_URL` | lihat keterangan | URL dasar aplikasi. `.env.example` berisi domain production tanpa skema; untuk lokal ganti menjadi `http://127.0.0.1:8000`. |
| `APP_LOCALE` / `APP_FALLBACK_LOCALE` | `en` | Bahasa bawaan. Pengguna tetap bisa memilih Bahasa Indonesia di Pengaturan. |
| `APP_FAKER_LOCALE` | `en_US` | Lokal data palsu untuk factory dan seeder. |
| `APP_MAINTENANCE_DRIVER` | `file` | Penyimpanan status mode maintenance. |
| `PHP_CLI_SERVER_WORKERS` | tidak diisi | Jumlah worker `php artisan serve`. Biarkan kosong untuk lokal. |
| `BCRYPT_ROUNDS` | `12` | Biaya hashing kata sandi. |
| `LOG_CHANNEL`, `LOG_STACK`, `LOG_LEVEL` | `stack`, `single`, `debug` | Log lokal ditulis ke `storage/logs/laravel.log`. Production memakai `stderr` dan `info`. |
| `LOG_DEPRECATIONS_CHANNEL` | `null` | Kanal untuk peringatan deprecation. |
| `AUTH_REGISTRATION_ENABLED` | `true` | Mengizinkan halaman daftar akun. Jika `false`, halaman `/register` mengembalikan 404. Akun pertama yang mendaftar menjadi `admin`; akun berikutnya menjadi `operator`. |
| `VITE_APP_NAME` | `${APP_NAME}` | Nama aplikasi untuk aset frontend. |

## 2. Database, sesi, cache, dan antrean

| Variabel | Default | Keterangan |
|---|---|---|
| `DB_CONNECTION` | `sqlite` | Proyek ini memakai SQLite. Untuk lokal, buat file `database/database.sqlite`. |
| `DB_DATABASE` | `database/database.sqlite` | Hanya perlu diisi jika file SQLite berada di lokasi lain (production: `/var/www/html/storage/app/database.sqlite`). |
| `DB_SQLITE_BUSY_TIMEOUT`, `DB_SQLITE_JOURNAL_MODE`, `DB_SQLITE_SYNCHRONOUS` | bawaan Laravel | Dipakai di production (`15000`, `WAL`, `NORMAL`) agar beberapa queue worker bisa menulis bersamaan. |
| `DB_HOST` … `DB_PASSWORD` | dikomentari | Hanya untuk database selain SQLite. |
| `SESSION_DRIVER` | `database` | Sesi disimpan di tabel `sessions`. |
| `SESSION_LIFETIME` | `120` | Lama sesi dalam menit. |
| `SESSION_ENCRYPT` | `false` | Production memakai `true`. |
| `SESSION_SECURE_COOKIE` | tidak diisi | Production memakai `true` (cookie hanya lewat HTTPS). |
| `SESSION_PATH`, `SESSION_DOMAIN` | `/`, `null` | Biarkan bawaan. |
| `BROADCAST_CONNECTION` | `log` | Tidak dipakai fitur utama. |
| `FILESYSTEM_DISK` | `local` | Bukti screenshot disimpan di `storage/app/private/evidence`. |
| `QUEUE_CONNECTION` | `database` | Run QA dijalankan sebagai job antrean di tabel `jobs`. |
| `DB_QUEUE_RETRY_AFTER` | `3720` | Detik sebelum job yang macet dicoba ulang. Harus **lebih besar** dari batas waktu job QA (`3600` detik) agar run panjang tidak diproses dua kali. |
| `CACHE_STORE` | `database` | Cache aplikasi, termasuk status kuota Gemini. |
| `MEMCACHED_HOST`, `REDIS_*` | bawaan Laravel | Tidak dipakai pada konfigurasi bawaan. |
| `AWS_*` | kosong | Tidak dipakai pada konfigurasi bawaan. |

## 3. Email

Email dipakai untuk kode reset kata sandi. Job pengirimannya berjalan di antrean `mail`, terpisah dari antrean QA.

| Variabel | Default | Keterangan |
|---|---|---|
| `MAIL_MAILER` | `log` | `log` menulis email ke `storage/logs/laravel.log` (cocok untuk lokal). Ganti ke `smtp` agar email benar-benar terkirim. |
| `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_REQUIRE_TLS` | `null`, `127.0.0.1`, `2525`, `false` | Pengaturan server SMTP. Contoh production: `smtp`, host relay, `587`, `true`. |
| `MAIL_USERNAME`, `MAIL_PASSWORD` | `null` | Kredensial SMTP. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `hello@example.com`, `${APP_NAME}` | Alamat pengirim. Gunakan alamat yang sudah diverifikasi di penyedia SMTP. |

## 4. Model AI

TRACE mendukung beberapa penyedia model. Penyedia untuk setiap pengguna dipilih di **Pengaturan → Koneksi model**; variabel di bawah ini mengatur penyedia yang dikelola server.

### Model server (OpenAI-compatible)

Dipakai saat pengguna memilih penyedia **Model server**.

| Variabel | Default | Keterangan |
|---|---|---|
| `MODEL_URL` | `http://127.0.0.1:11434/v1` | Endpoint yang kompatibel dengan OpenAI (sebelum `/chat/completions`). Default-nya Ollama lokal. Jangan ada spasi di awal nilai. |
| `MODEL_NAME` | `qwen3:1.7b` | ID model di endpoint tersebut. |
| `MODEL_API_KEY` | kosong | Wajib jika endpoint memakai autentikasi. |
| `MODEL_REASONING_EFFORT` | kosong | Tingkat penalaran yang didukung model. `none` mematikan *thinking* pada model yang kompatibel. |
| `MODEL_TIMEOUT` | `1200` | Batas waktu satu permintaan model (detik). |
| `MODEL_IDLE_TIMEOUT` | `1200` | Batas waktu tanpa token baru saat streaming (detik). |
| `MODEL_REPAIR_TIMEOUT` | `2400` | Batas waktu permintaan model untuk menyusun perbaikan (detik). |

### Google AI Studio (dikelola server)

Dipakai saat pengguna memilih **Google AI Studio (dikelola server)**. Ini adalah penyedia bawaan untuk akun baru.

| Variabel | Default | Keterangan |
|---|---|---|
| `GEMINI_API_KEY_1` … `GEMINI_API_KEY_3` | kosong | API key dari [Google AI Studio](https://aistudio.google.com/apikey). Minimal satu harus diisi. Beberapa key dipakai bergiliran (*round-robin*) pada setiap tingkat model untuk memperbesar kuota. |
| `GEMINI_MODELS` | hierarki bawaan | Daftar ID model dipisahkan koma, untuk mengganti urutan bawaan: `gemini-4-hydrogen` → `gemini-3.8-flash` → `gemini-3.6-flash` → `gemini-3.5-flash-lite` → `gemini-3.1-flash-lite` → `gemma-4-31b-it` → `gemma-4-26b-a4b-it`. Biarkan kosong kecuali ada model yang tidak tersedia untuk key Anda. |
| `GEMINI_TOOL_PACE_MS` | `12000` | Jeda minimum antar-langkah alat (tool call) Gemini dalam milidetik, untuk menjaga batas permintaan per menit. Dibatasi antara `0` dan `60000`. Nilai lebih kecil mempercepat run tetapi lebih cepat menghabiskan kuota. |
| `GEMINI_BASE_URL` | kosong | Gateway API resmi pengganti endpoint Google (misalnya Cloudflare AI Gateway). Juga dibaca browser worker. |
| `GEMINI_PROXY_URL` | kosong | Proxy keluar di wilayah yang didukung Google, bila server berada di wilayah yang diblokir. Juga dibaca browser worker. |

### Senopati (cadangan terakhir)

| Variabel | Default | Keterangan |
|---|---|---|
| `SENOPATI_API_KEY` | kosong | API key gateway Senopati ITS (`https://senopati.lab-alpro.com/llm-gateway/v1`). Dipakai setelah semua model dan key Google habis atau tidak tersedia. |
| `SENOPATI_MODEL` | `qwen3:14b` | Model yang dipakai di gateway Senopati. |

## 5. Pengujian browser dan agen QA

| Variabel | Default | Keterangan |
|---|---|---|
| `AUTOQA_MAX_STEPS` | `40` | Batas jumlah langkah agen dalam satu perjalanan browser. |
| `AUTOQA_BROWSER_REVIEW_TIMEOUT` | `600` | Batas waktu tinjauan browser mode standar (detik). `.env.example` mengisi `1800`. |
| `AUTOQA_BROWSER_REVIEW_EXTENDED_TIMEOUT` | `1200` | Batas waktu tinjauan mode diperluas (detik). `.env.example` mengisi `3600`. |
| `AUTOQA_MASTER_PLANNER` | `true` | Mengaktifkan perencana yang menyusun skenario sebelum agen menjelajah. |

## 6. Browser worker

Browser worker adalah proses Node.js + Playwright di folder [`worker/`](../worker) yang menjalankan Chromium untuk menguji website. Detail: [BROWSER_WORKER.md](BROWSER_WORKER.md).

| Variabel | Default | Keterangan |
|---|---|---|
| `BROWSER_WORKER_URL` | `http://127.0.0.1:3001` | Alamat worker yang dihubungi Laravel. |
| `BROWSER_WORKER_TOKEN` | **wajib** | Rahasia bersama Laravel dan worker, **minimal 24 karakter**. Worker menolak berjalan tanpa token ini. Tempel **hasil** perintah pembuat token, bukan perintahnya (lihat [TROUBLESHOOTING.md](TROUBLESHOOTING.md#env-gagal-dibaca-failed-to-parse-dotenv-file)). |
| `BROWSER_WORKER_HOST` | `127.0.0.1` | Alamat yang didengarkan worker. Hanya `127.0.0.1` atau `::1` yang diterima; worker sengaja tidak bisa dibuka ke jaringan. |
| `BROWSER_WORKER_PORT` | `3001` | Port worker. Jika diubah, ubah juga `BROWSER_WORKER_URL`. |
| `BROWSER_WORKER_TIMEOUT` | `90` | Batas waktu satu permintaan Laravel ke worker (detik). |
| `BROWSER_MAX_SESSIONS` | `4` | Jumlah sesi browser bersamaan, dibatasi `1` sampai `8`. Turunkan di laptop dengan RAM kecil. |
| `PLAYWRIGHT_BROWSERS_PATH` | cache Playwright | Lokasi unduhan Chromium. Harus sama saat `npx playwright install` dan saat worker berjalan. |

## 7. Target localhost

Website lokal sekarang diuji melalui **Cloudflare quick tunnel**: jalankan `cloudflared tunnel --url http://localhost:PORT` di mesin yang menjalankan website, lalu tempel URL `https://*.trycloudflare.com` di form proyek. URL tunnel diperlakukan sebagai target publik, sehingga tidak perlu didaftarkan di `.env`.

Dua variabel berikut dipertahankan untuk mode *direct localhost* lama dan untuk origin preview perbaikan:

| Variabel | Default | Keterangan |
|---|---|---|
| `AUTOQA_LOCAL_TARGETS` | kosong | Daftar origin localhost yang diizinkan, dipisahkan koma, ditulis persis termasuk skema dan port, misalnya `http://127.0.0.1:8080,http://127.0.0.1:8081`. `localhost` dan `127.0.0.1` dianggap berbeda. Restart worker dan queue setelah mengubahnya. |
| `AUTOQA_ALLOW_LOOPBACK_LOCALHOST` | `false` | Jika `true`, semua port `localhost`/`127.0.0.1` diizinkan pada mode direct localhost lama. **Hanya untuk pengembangan lokal**, jangan aktifkan di server. |

## 8. GitHub App

Dibutuhkan untuk membaca kode repositori dan membuat pull request perbaikan. Tidak dibutuhkan untuk run *Checks only* tanpa repositori. Panduan pendaftaran: [GITHUB_SETUP.md](GITHUB_SETUP.md).

| Variabel | Default | Keterangan |
|---|---|---|
| `GITHUB_APP_ID` | kosong | ID numerik GitHub App. |
| `GITHUB_APP_SLUG` | kosong | Nama URL App (bagian `github.com/apps/<slug>`). Tanpa ini, tombol **Pasang di GitHub** tidak muncul. |
| `GITHUB_APP_CLIENT_ID`, `GITHUB_APP_CLIENT_SECRET` | kosong | Kredensial OAuth App, untuk menghubungkan akun GitHub pengguna. |
| `GITHUB_APP_PRIVATE_KEY_PATH` | kosong | Path absolut ke file kunci privat `.pem` App. Simpan di luar folder proyek; di production dipasang di `/run/autoqa-secrets`. |
| `GITHUB_APP_INSTALLATION_ID` | kosong | Opsional. Mengunci instalasi tertentu; jika kosong, instalasi dicari otomatis dari repositori. |
| `GITHUB_API_VERSION` | `2026-03-10` | Versi REST API GitHub yang diminta. |

## 9. Repair runner dan sandbox

Hanya dibutuhkan untuk mode **QA and repair**. Panduan: [REPAIR_RUNNER.md](REPAIR_RUNNER.md).

| Variabel | Default | Keterangan |
|---|---|---|
| `AUTOQA_RUNNER_IMAGE` | kosong | Image Docker tepercaya per repositori untuk menjalankan test verifikasi perbaikan. |
| `AUTOQA_PREVIEW_ORIGIN` | `http://127.0.0.1:8081` | Origin tempat preview hasil perbaikan dijalankan. Origin ini juga harus diizinkan di `AUTOQA_LOCAL_TARGETS`. |
| `AUTOQA_RUNNER_TIMEOUT` | `240` | Batas waktu runner (detik). |
| `AUTOQA_SANDBOX_MODE` | `docker` | Sandbox interaktif agen perbaikan: `docker`, `local`, `auto` (Docker bila image tersedia, selain itu lokal), atau `disabled`. |
| `AUTOQA_SANDBOX_IMAGE` | `autoqa-sandbox:local` | Image Docker untuk sandbox. |
| `AUTOQA_SANDBOX_TIMEOUT` | `300` | Batas waktu satu perintah di sandbox (detik). |
| `AUTOQA_SANDBOX_MEMORY` | `2g` | Batas memori kontainer sandbox. |
| `AUTOQA_SANDBOX_CPUS` | `1.5` | Batas CPU kontainer sandbox. |
| `AUTOQA_SANDBOX_PIDS` | `256` | Batas jumlah proses di kontainer sandbox. |
| `AUTOQA_SANDBOX_TMPFS_SIZE` | `512m` | Ukuran `/tmp` di memori kontainer sandbox. |
| `AUTOQA_QUEUE_WORKERS` | `3` | Jumlah replika queue worker di [`compose.yml`](../compose.yml). Tidak berpengaruh saat menjalankan `php artisan queue:work` secara manual. |

## 10. Variabel lanjutan yang tidak ada di `.env.example`

Variabel ini dibaca kode tetapi jarang perlu diubah.

### Laravel (`config/autoqa.php`)

| Variabel | Default | Keterangan |
|---|---|---|
| `AUTOQA_BROWSER_MIN_ACTIONS` | `10` | Jumlah aksi browser minimum sebelum agen boleh menyelesaikan tinjauan. |
| `AUTOQA_BROWSER_THINKING_LEVEL` | `medium` | Tingkat penalaran model saat menjelajah browser. |
| `AUTOQA_BROWSER_TURN_TIMEOUT` | `150` | Batas waktu satu giliran model saat menjelajah (detik). |
| `AUTOQA_BROWSER_TURN_IDLE_TIMEOUT` | `90` | Batas waktu tanpa token baru dalam satu giliran browser (detik). |
| `AUTOQA_BROWSER_MAX_THINKING_SECONDS` | `75` | Batas lama *thinking* per giliran browser (detik). |
| `AUTOQA_BROWSER_MAX_THOUGHT_CHARS` | `16000` | Batas panjang teks *thinking* per giliran browser. |
| `AUTOQA_REPAIR_TURN_TIMEOUT` | `420` | Batas waktu satu giliran model saat memperbaiki (detik). |
| `AUTOQA_REPAIR_TURN_IDLE_TIMEOUT` | `180` | Batas waktu tanpa token baru dalam satu giliran perbaikan (detik). |
| `AUTOQA_REPAIR_MAX_THINKING_SECONDS` | `240` | Batas lama *thinking* per giliran perbaikan (detik). |
| `AUTOQA_REPAIR_MAX_THOUGHT_CHARS` | `48000` | Batas panjang teks *thinking* per giliran perbaikan. |
| `AUTOQA_SANDBOX_ROOT` | kosong | Folder kerja sandbox. Harus path absolut gaya POSIX (diawali `/`); di Windows nilai seperti `C:\...` diabaikan dan folder bawaan di `storage/app/qa` dipakai. |
| `AUTOQA_SANDBOX_MAX_EXTRACT_FILES` | `12000` | Batas jumlah file saat mengekstrak arsip repositori. |
| `AUTOQA_SANDBOX_MAX_EXTRACT_BYTES` | `536870912` | Batas ukuran ekstraksi arsip (512 MB). |

### Browser worker (`worker/`)

| Variabel | Default | Keterangan |
|---|---|---|
| `BROWSER_EVIDENCE_DIR` (atau `EVIDENCE_DIR`) | `storage/app/private/evidence/` | Folder penyimpanan screenshot dan trace bukti. |
| `PLAYWRIGHT_EXECUTABLE_PATH` | Chromium dari Playwright | Path executable browser khusus. Dipakai image Docker worker. |
| `BROWSER_CHROMIUM_SANDBOX` | `false` | Jika `true`, Chromium berjalan dengan sandbox bawaannya. |
| `AUTOQA_REAL_BROWSER_TEST` | tidak diisi | Mengaktifkan test integrasi worker yang benar-benar membuka browser. |

## 11. Contoh konfigurasi

### Pengembangan lokal dengan Gemini

Cukup ubah bagian berikut dari `.env.example`; sisanya biarkan bawaan.

```dotenv
APP_URL=http://127.0.0.1:8000
APP_KEY=base64:...                  # hasil php artisan key:generate

BROWSER_WORKER_TOKEN=3f9c...        # 48 karakter acak, minimal 24
GEMINI_API_KEY_1=AQ....             # dari aistudio.google.com/apikey
```

Lalu pilih **Google AI Studio (dikelola server)** di **Pengaturan → Koneksi model**.

### Pengembangan lokal dengan Ollama

```dotenv
MODEL_URL=http://127.0.0.1:11434/v1
MODEL_NAME=qwen3:1.7b
MODEL_API_KEY=
```

Jalankan `ollama pull qwen3:1.7b` dan `ollama serve`, lalu pilih **Model server** di **Pengaturan → Koneksi model**.

### Production

Mulai dari [`.env.production.example`](../.env.production.example). Perbedaan utamanya: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` dengan `https://`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true`, `LOG_CHANNEL=stderr`, `MAIL_MAILER=smtp`, dan `AUTOQA_LOCAL_TARGETS` dikosongkan.
