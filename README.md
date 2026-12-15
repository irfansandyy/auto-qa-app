# TRACE Agentic (Auto QA)

**TRACE Agentic** adalah platform *Quality Assurance* otonom berbasis **Laravel 13**, **Livewire 4**, **Playwright**, dan **Agen AI** yang menguji aplikasi web secara otomatis, mendiagnosis bug berdasarkan kode sumber di GitHub, memverifikasi perbaikan di lingkungan sandbox terisolasi, hingga membuka (dan menggabungkan) *Pull Request* secara otomatis.

Mendukung proyek **multi-stack** (Laravel/PHP, React, Next.js, Vue, Vite, Express, Python/Django/FastAPI/Flask, hingga web statis HTML).

## Arsitektur

```mermaid
flowchart LR
    U[Pengguna] --> L[Laravel + Livewire]
    L --> Q[Queue: ExecuteQaRun]
    Q --> A[QaAgent]
    A <--> M[LLM: Gemini, cadangan Senopati]
    A --> B[Worker Playwright]
    A --> S[Sandbox Docker]
    A --> G[GitHub App: draft PR]
    L --> D[(SQLite)]
```

Laporan run dapat diunduh dari halaman run, atau lewat `php artisan qa:report {id}`.

## Kontribusi anggota

| Nama | NRP | Kontribusi |
|---|---|---|
| Mochamad Irfan Sandy | 5025241127 | Pengembang utama: Laravel, agen AI, worker, sandbox, GitHub App, deploy |
| Pradhipta Raja Mahendra | 5025241055 | Logo TRACE pada halaman auth, dashboard, dan docs GitHub App, perbaikan test suite agar lulus di Windows, 121 test PHPUnit dan 23 test browser worker baru, troubleshooting, testing, contributing, changelog, dan SECURITY.md |
| Himawan Rakha Badra | 5025241028 | Menguji fungsional website TRACE, membuat halaman error HTTP 403–503, favicon, dynamic page title, dan print stylesheet beserta test PHPUnit-nya,dokumentasi skema tool agen dan ERD. Menyusun laporan FP, laporan individu, buku petunjuk HKI, dan presentasi |
| Mohammad Najib Bahrudin | 5025241230 | Sebagai kakang mbakyu trenggalek juga juara pimnas double winner |
| Arya Rangga Putra Pratama | 5025241072 | mengembangkan fitur pelaporan lengkap (Markdown/PDF, QA Score, grafik keparahan, perbandingan run, ringkasan AI), manajemen peran pengguna, serta mode awal sandbox Docker |
| Hisyam Syafa Raditya | 5025241130 | Desktop application, Pengaturan target website lokal agar dapat diuji melalui Cloudflare Tunnel, fitur chatbot (tugas mingguan) |

---

## Tim Pengembang

1. **Mochamad Irfan Sandy** — `5025241127`
2. **Himawan Rakha Badra** — `5025241028`
3. **Pradhipta Raja Mahendra** — `5025241055`
4. **Arya Rangga Putra Pratama** — `5025241072`
5. **Hisyam Syafa Raditya** — `5025241132`
6. **Mohammad Najib Bahrudin** — `5025241230`

---

## Buku Panduan Pengguna (User Guide)

Panduan ini menjelaskan langkah demi langkah menggunakan **TRACE Agentic** (baik pada versi *hosted* di Azure maupun instalasi lokal) mulai dari masuk ke aplikasi hingga sistem dapat membuat **Pull Request otomatis** ke repositori GitHub target (termasuk repositori milik orang lain/kolaborator).

### 1. Mengakses Aplikasi & Masuk

- **Versi Production (Azure):** Buka `https://trace-agentic.southeastasia.cloudapp.azure.com/login`
- **Versi Lokal:** Buka `http://127.0.0.1:8000`
- Masuk menggunakan akun operator yang terdaftar (atau daftar pada instalasi baru melalui halaman `/register`).

![Halaman Login TRACE Agentic](docs/images/guide-1-login.png)

- Setelah masuk, Anda dapat mengatur **Foto profil**, bahasa (**Indonesia / English**), tampilan (**Terang / Gelap**), serta **Warna aksen** melalui menu akun (ikon titik tiga di kiri bawah sidebar) → **Pengaturan**.

---

### 2. Menghubungkan Model AI (Pengaturan)

Sebelum menjalankan QA, pastikan koneksi model AI sudah aktif:

1. Buka menu akun (pojok kiri bawah) → **Pengaturan** → bagian **Koneksi model**.
2. Pilih penyedia AI:
   - **Google AI Studio (dikelola server)** *(bawaan)*: Menggunakan kunci API server dengan cadangan otomatis ke **Senopati ITS** jika dikonfigurasi. Tidak perlu memasukkan kunci API pribadi.
   - **Model server (`local`)**: Menggunakan model lokal/gateway yang dikonfigurasi di server.
   - **Penyedia Pribadi (`OpenAI`, `Anthropic Claude`, `Google Gemini`, `DeepSeek`, `API kompatibel lainnya`)**: Masukkan **Nama model**, **URL dasar API** (jika custom), dan **Kunci API** Anda.
3. Klik **Simpan koneksi model**.

![Halaman Pengaturan Model AI, Preferensi, dan Koneksi GitHub](docs/images/guide-2-settings.png)

---

### 3. Menghubungkan GitHub & Memberi Akses Repo (Termasuk Repo Orang Lain)

Agar TRACE Agentic dapat membaca kode sumber, membuat *branch* perbaikan (`agent/fix-*`), dan membuka *Pull Request* secara otomatis, **dua hal** harus terhubung: **Instalasi GitHub App** pada repositori target dan **Akun GitHub Anda** di TRACE.

#### A. Pasang GitHub App pada Repositori Target
1. Di TRACE, buka **Pengaturan** → bagian **Koneksi GitHub** → klik **Pasang di GitHub** (atau buka halaman instalasi aplikasi GitHub `pbkk-agentic-qa-bot`).
2. Pilih akun GitHub atau organisasi pemilik repositori target (pilih **Configure** jika aplikasi sudah pernah dipasang di akun tersebut).
3. Pada bagian **Repository access**, pilih **Only select repositories**, lalu pilih repositori yang ingin diuji dan diperbaiki.
4. Pastikan izin berikut disetujui saat instalasi:
   - **Contents**: *Read and write* (membaca kode, membuat branch & commit perbaikan)
   - **Pull requests**: *Read and write* (membuat draf PR, komentar, & auto-merge)
   - **Checks & Commit statuses**: *Read-only* (memantau status CI di ruang kerja PR)
   - **Metadata**: *Read-only* (otomatis)
5. Klik **Install** / **Save**.

> **Bagaimana jika ingin menguji dan Auto-PR ke repositori GitHub milik orang lain?**
> 1. Pemilik repositori (atau admin organisasi) harus **memasang GitHub App** (`pbkk-agentic-qa-bot`) pada repositori tersebut dan menyetujui izin di atas.
> 2. Akun GitHub yang Anda hubungkan di TRACE harus memiliki **akses tulis (*Write / Maintain / Admin*)** pada repositori tersebut (misalnya diundang sebagai *Collaborator*).
> 3. Jika repositori bersifat *public* atau Anda tidak memiliki akses tulis, gunakan mode **Pemeriksaan saja** (laporan & usulan perbaikan tanpa membuat PR langsung di repo asli, atau fork repositori tersebut ke akun Anda terlebih dahulu).

#### B. Hubungkan Akun GitHub Anda di TRACE
1. Kembali ke **Pengaturan** di TRACE → bagian **Koneksi GitHub**.
2. Klik **Hubungkan GitHub**, lalu otorisasikan akun GitHub Anda melalui GitHub OAuth.
3. Setelah berhasil, status akan menampilkan **Terhubung sebagai `@username-anda`**.

---

### 4. Membuat & Mengonfigurasi Proyek

1. Pada sidebar kiri atas, klik menu *project switcher* → pilih **Proyek baru**.
2. Isi detail proyek:
   - **Nama proyek**: Nama identifikasi proyek Anda.
   - **URL situs web**: Alamat website yang sudah berjalan dan bisa diakses browser (contoh: `https://staging.aplikasianda.com`).
     - Untuk pengujian **Situs lokal (`localhost`)**, ubah **Lokasi situs web** ke **Situs web lokal**, jalankan `cloudflared tunnel --url http://localhost:PORT` pada mesin yang menjalankan aplikasi, lalu tempel URL `https://*.trycloudflare.com` yang dihasilkan. Direct localhost dan provider tunnel lain tidak didukung.
   - **Repositori GitHub *(opsional)***: Masukkan URL lengkap repositori (contoh: `https://github.com/username/nama-repo`). *Biarkan kosong jika hanya ingin menguji tampilan website tanpa analisis kode & PR.*
3. Pilih **Kebijakan perbaikan**:
   - **QA dan perbaikan**: Mengizinkan TRACE membuat perbaikan terverifikasi pada *branch* terpisah dan membuka *Pull Request*.
   - **Pemeriksaan saja**: Hanya menjalankan pemeriksaan dan menyimpan usulan perbaikan untuk ditinjau tanpa mengubah repo.
4. **Versi sumber dan branch *(opsional / lanjutan)***:
   - **Branch dasar**: Isi nama branch target (misal `main`).
   - **Commit SHA terpasang**: Masukkan 40 karakter commit SHA yang sedang aktif di website target (atau pastikan website mengirimkan header respons HTTP `X-AutoQA-Commit`). Jika kosong, TRACE akan meninjau dari commit terbaru di branch terpilih.
5. Klik **Simpan proyek**.
6. Buka proyek tersebut → klik **Periksa koneksi** untuk memastikan TRACE dan GitHub App benar-benar memiliki akses baca/tulis ke repositori target.

![Formulir Pembuatan Proyek Baru di TRACE Agentic](docs/images/guide-3-new-project.png)

---

### 5. Mengatur Fokus QA (Rule Engine) & Menjalankan Pengujian

1. *(Opsional)* Buka tab **Rule Engine** di sidebar untuk mencari atau memilih aturan/sektor QA yang ingin diprioritaskan (misalnya *Aksesibilitas*, *Antarmuka*, *Pengalaman pengguna*, *Logika backend*, dll.) serta mengatur **Fokus QA**.

![Halaman Rule Engine dan Fokus QA](docs/images/guide-5-rules.png)

2. Kembali ke tab **Pengujian**, buka bagian **Pengaturan pengujian** untuk mengatur parameter pengujian:
   - **Mode pengujian**:
     - `Pemeriksaan saja`: Menjalankan agen browser & audit kode lalu menghasilkan laporan temuan.
     - `Periksa dan perbaiki`: Menguji website, mencari kegagalan yang dapat direproduksi, mendiagnosis kode, membuat *patch* perbaikan + tes regresi, memverifikasi, lalu memublikasikan ke GitHub.
   - **Mode Pull Request & penggabungan** *(jika memilih Periksa dan perbaiki)*:
     - **Buat draf Pull Request otomatis**: TRACE otomatis membuka *Draft PR* setelah seluruh verifikasi lulus.
     - **Konfirmasi sebelum Pull Request (tinjau di TRACE dahulu)**: TRACE menyiapkan perbaikan dan menunggu persetujuan manual Anda di tab **Perubahan**.
     - **Pull Request otomatis & gabungkan ke repo (auto-merge)**: TRACE membuka PR dan mengaktifkan *auto-merge* setelah syarat repo GitHub terpenuhi.
   - **Kedalaman pemeriksaan**: `Standar` (lebih cepat, terfokus) atau `Mendalam` (lebih banyak skenario & aturan).
   - **Arahan pengujian *(opsional)***: Tuliskan skenario spesifik yang ingin diuji (misal: *"fokus pada halaman harga dan tampilannya di ponsel"*), atau klik **Buat prompt** agar AI menyusunnya secara otomatis.
   - **Akun uji situs *(opsional)***: Jika website target memerlukan login, masukkan email/password akun uji khusus (*disposable test account*). Aktifkan *Izinkan perubahan data uji* jika pengujian boleh mengubah data sementara.
3. Klik **Mulai pemeriksaan** atau **Mulai pemeriksaan dan perbaikan** di pojok kanan atas.

![Halaman Pengujian dan Pengaturan Pengujian](docs/images/guide-4-workspace-runs.png)

---

### 6. Memantau Proses, Meninjau Hasil, & Auto Pull Request

Saat pengujian berjalan, Anda dapat memantau aktivitas agen secara *real-time* di layar:

1. **Eksplorasi & Pengujian Browser (Playwright)**: Agen AI menavigasi halaman, mengisi formulir, menekan tombol, dan mencatat error HTTP maupun asersi browser beserta bukti *screenshot* dan file *trace*.
2. **Diagnosis & Pembuatan Patch**: Jika ditemukan bug dan repositori terhubung, agen membaca kode terkait sesuai commit yang terpasang dan menyusun perbaikan kecil disertai tes regresi baru.
3. **Verifikasi Sandbox Terisolasi (6 Gerbang Keamanan)**:
   Sebelum perbaikan dipublikasikan menjadi PR, sistem menjalankan verifikasi berlapis:
   - *Baseline suite*: Suite tes awal pada kode asli lulus.
   - *Regression assertion failure*: Tes regresi baru terbukti gagal pada kode asli (membuktikan bug nyata).
   - *Repaired regression*: Tes regresi baru lulus setelah patch diterapkan.
   - *Repaired suite*: Seluruh suite tes lulus setelah patch diterapkan.
   - *Browser replay*: Skenario browser yang sebelumnya gagal berhasil diulang pada versi perbaikan.
   - *Normal control journey*: Alur normal aplikasi tetap berjalan tanpa regresi baru.
4. **Publikasi Otomatis ke GitHub**:
   - Jika seluruh gerbang verifikasi lulus dan kebijakan proyek mengizinkan, TRACE membuat branch baru (`agent/fix-...`), melakukan commit menggunakan identitas bot GitHub App, dan membuka **Pull Request** di repositori GitHub target.
   - Anda dapat meninjau *diff* kode, perbandingan visual (*before/after*), riwayat commit, serta status CI & PR langsung dari tab **Perubahan**, **Penjelajah berkas**, **Git**, dan **Pull request** di TRACE.

![Halaman Pull Request dan Status Akses Repositori](docs/images/guide-6-pull-requests.png)

---

### 7. Pemecahan Masalah Umum (Pengguna)

| Masalah yang Muncul | Penyebab & Solusi |
| --- | --- |
| Tombol **Pasang di GitHub** tidak muncul | Konfigurasi `GITHUB_APP_SLUG` di server belum diisi oleh operator. |
| **Akses repositori ditolak** saat *Periksa koneksi* | Pastikan repositori sudah dipilih di instalasi GitHub App, akun GitHub Anda sudah dihubungkan di **Pengaturan**, dan Anda memiliki akses ke repo tersebut. |
| Hanya bisa membuat laporan / **PR tidak terbuat** | Periksa apakah izin `Contents` dan `Pull requests` sudah **Read and write** dan disetujui oleh pemilik repo, serta pastikan mode proyek diatur ke **QA dan perbaikan**. |
| Situs `localhost` gagal diakses saat pakai server Azure | Server Azure tidak bisa mengakses `localhost` laptop Anda langsung; gunakan Cloudflare quick tunnel (`cloudflared tunnel --url http://localhost:PORT`) lalu tempel URL `https://*.trycloudflare.com`, atau jalankan TRACE secara lokal. |
| Model AI gagal merespons / *timeout* | Cek koneksi penyedia model di **Pengaturan → Koneksi model** atau ganti ke penyedia cadangan. |

---

## Panduan Teknis: Menjalankan di Lokal (Development)

Persyaratan: PHP 8.3+ (ekstensi SQLite, cURL, OpenSSL, mbstring, XML), Composer, Node 22+, dan lingkungan Chromium yang kompatibel. Docker diperlukan jika ingin mengaktifkan verifikasi perbaikan (*repair runner*) terisolasi.

```bash
composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci
npm run build
```

Atur `BROWSER_WORKER_TOKEN` yang unik di `.env` (minimal 24 karakter; gunakan `openssl rand -hex 24`). Jangan menimpa `.env` atau `APP_KEY` yang sudah ada saat melakukan pembaruan.

Jalankan **Playwright Browser Worker** di terminal pertama:

```bash
cd worker
npm ci
npx playwright install chromium
npm start
```

Jalankan **Web Server Laravel** di terminal kedua (pada root proyek):

```bash
php artisan serve --host=127.0.0.1 --port=8000
```

Jalankan **Queue Worker** di terminal ketiga (pada root proyek):

```bash
php artisan queue:work --timeout=3600 --tries=0 --sleep=1
```

Buka [http://127.0.0.1:8000](http://127.0.0.1:8000) untuk membuat akun operator pertama.

Panduan pendukung:

- [docs/LOCAL_SETUP_WINDOWS.md](docs/LOCAL_SETUP_WINDOWS.md): langkah lengkap menjalankan TRACE di Windows dengan PowerShell.
- [docs/ENV_REFERENCE.md](docs/ENV_REFERENCE.md): penjelasan setiap variabel `.env` beserta nilai bawaannya.
- [docs/TROUBLESHOOTING.md](docs/TROUBLESHOOTING.md): pesan error yang sering muncul dan cara mengatasinya.
- [docs/TESTING.md](docs/TESTING.md): cara menjalankan dan menulis test, serta apa yang dijalankan CI.
- [CONTRIBUTING.md](CONTRIBUTING.md): alur branch, format commit, dan pull request.
- [docs/DEMO.md](docs/DEMO.md): skenario demo dengan website contoh berisi bug yang sudah diketahui.
- [SECURITY.md](SECURITY.md): cara melaporkan celah keamanan secara privat dan ruang lingkupnya.
- [docs/AGENT_TOOLS.md](docs/AGENT_TOOLS.md): referensi tool yang dipanggil agen AI (parameter, batasan, contoh hasil, dan format error).
- [docs/DATABASE.md](docs/DATABASE.md): skema database, diagram relasi, dan arti setiap kolom.
- [docs/QA_REVIEW.md](docs/QA_REVIEW.md): hasil pengujian manual dan review UI website TRACE produksi.

### Konfigurasi Model Lokal, Target Lokal, & Repair Runner

- **Model Lokal (Ollama / Gateway):** Contoh bawaan menggunakan `MODEL_URL=http://127.0.0.1:11434/v1` dan `MODEL_NAME=qwen3:1.7b` (atau endpoint OpenAI-compatible lain seperti Senopati ITS). `MODEL_API_KEY` bersifat opsional untuk server lokal tanpa autentikasi.
- **Target Website Lokal:** Jalankan Cloudflare quick tunnel di mesin yang menjalankan aplikasi (`cloudflared tunnel --url http://localhost:8080`), lalu tempel URL `https://*.trycloudflare.com` pada form proyek. URL yang tersimpan akan diperlakukan sebagai target publik. Variabel `AUTOQA_LOCAL_TARGETS` dipertahankan untuk proyek lama yang masih memakai direct localhost dan untuk origin preview repair. Detail worker: [docs/BROWSER_WORKER.md](docs/BROWSER_WORKER.md).
- **GitHub App Server:** Panduan lengkap registrasi App dan pemasangan kunci RSA PEM tersedia di [docs/GITHUB_SETUP.md](docs/GITHUB_SETUP.md).
- **Repair Runner Docker:** Ikuti [docs/REPAIR_RUNNER.md](docs/REPAIR_RUNNER.md) untuk menyiapkan image Docker per-repositori yang tepercaya dan mengisi `AUTOQA_RUNNER_IMAGE`.

---

## Automatic Deployments to Azure

Untuk stack Docker Compose produksi, Nginx, dan sertifikat HTTPS, ikuti [Azure VM deployment guide](docs/AZURE_DEPLOYMENT.md).

GitHub Actions menjalankan **Quick tests** pada setiap pull request dan push ke `main` (batas waktu 55 detik setelah setup PHP dan Composer). Saat push ke `main` lulus, job **Deploy to Azure** menggunakan GitHub OpenID Connect untuk memicu VM runner, mengambil commit teruji, memperbarui pengaturan baru dari `.env.production.example` tanpa menimpa secret VM, membangun ulang image, menjalankan migrasi, dan memeriksa kesehatan HTTPS di `/up`.

### Install the VM runner once

Jalankan perintah berikut pada checkout produksi di VM (pastikan berada di `main` tanpa perubahan lokal dan user memiliki akses Docker tanpa `sudo`):

```bash
git pull --ff-only origin main
docker compose version
python3 --version
chmod 600 .env
sudo install -d -m 0755 /etc/autoqa
sudo install -o root -g root -m 0755 deploy/azure-run-command.sh /usr/local/sbin/autoqa-deploy
sudo test -e /etc/autoqa/deploy.conf || sudo install -o root -g root -m 0600 /dev/null /etc/autoqa/deploy.conf
sudoedit /etc/autoqa/deploy.conf
```

Isi `/etc/autoqa/deploy.conf`:

```dotenv
DEPLOY_USER=YOUR_LINUX_USER
REPO_DIR=/home/YOUR_LINUX_USER/auto-qa-app
GITHUB_REPOSITORY=irfansandyy/auto-qa-app
HEALTH_URL=https://trace-agentic.southeastasia.cloudapp.azure.com/up
HEALTH_ADDRESS=127.0.0.1
```

### Authorize GitHub Actions in Azure once

1. Di GitHub, buka **Settings → Environments → `production`**. Batasi **Deployment branches and tags** hanya ke `main` dan aktifkan proteksi check **Quick tests**.
2. Buat *user-assigned managed identity* di Azure dengan *federated credential* untuk environment `production` (ambil subject OIDC dengan `gh api repos/irfansandyy/auto-qa-app --jq '"repo:\(.owner.login)@\(.owner.id)/\(.name)@\(.id):environment:production"'`):

```bash
resource_group=YOUR_AZURE_RESOURCE_GROUP
vm_name=YOUR_AZURE_VM_NAME
oidc_subject='YOUR_GITHUB_OIDC_SUBJECT'
identity=autoqa-github-production

subscription=$(az account show --query id -o tsv)
tenant=$(az account show --query tenantId -o tsv)
subscription_scope="/subscriptions/$subscription"
group_scope="$subscription_scope/resourceGroups/$resource_group"
vm_id=$(az vm show -g "$resource_group" -n "$vm_name" --query id -o tsv)
location=$(az vm show -g "$resource_group" -n "$vm_name" --query location -o tsv)

az identity create -g "$resource_group" -n "$identity" -l "$location" --output none
az identity federated-credential create -g "$resource_group" --identity-name "$identity" \
  --name github-production --issuer https://token.actions.githubusercontent.com \
  --subject "$oidc_subject" --audiences api://AzureADTokenExchange --output none
principal=$(az identity show -g "$resource_group" -n "$identity" --query principalId -o tsv)
client=$(az identity show -g "$resource_group" -n "$identity" --query clientId -o tsv)

run_role=$(jq -cn --arg scope "$group_scope" --arg name "Auto QA Deploy - $resource_group" \
  '{Name:$name,Description:"Run Auto QA deployment on the assigned VM",Actions:["Microsoft.Compute/virtualMachines/read","Microsoft.Compute/virtualMachines/runCommand/action"],AssignableScopes:[$scope]}')
read_role=$(jq -cn --arg scope "$subscription_scope" --arg name "Auto QA Deployment Status - $resource_group" \
  '{Name:$name,Description:"Read Azure Compute async deployment status",Actions:["Microsoft.Compute/locations/operations/read","Microsoft.Resources/subscriptions/read"],AssignableScopes:[$scope]}')
run_role_id=$(az role definition create --role-definition "$run_role" --query name -o tsv)
read_role_id=$(az role definition create --role-definition "$read_role" --query name -o tsv)

az role assignment create --assignee-object-id "$principal" --assignee-principal-type ServicePrincipal \
  --role "$run_role_id" --scope "$vm_id" --output none
az role assignment create --assignee-object-id "$principal" --assignee-principal-type ServicePrincipal \
  --role "$read_role_id" --scope "$subscription_scope" --output none

printf 'AZURE_CLIENT_ID=%s\nAZURE_TENANT_ID=%s\nAZURE_SUBSCRIPTION_ID=%s\nAZURE_RESOURCE_GROUP=%s\nAZURE_VM_NAME=%s\n' \
  "$client" "$tenant" "$subscription" "$resource_group" "$vm_name"
```

Tambahkan kelima nilai di atas sebagai **Environment variables** pada GitHub environment `production`. Catatan deploy di VM tersimpan di `.git/autoqa-deployed` dan `.git/autoqa-deploy.log`.

---

## Verifikasi & Batasan Sistem

```bash
php artisan test --compact
npm run build
cd worker && npm test
```

- Pengujian otomatis menggunakan *fake outbound responses* sehingga tidak menguji akses GitHub maupun kemampuan model secara langsung; verifikasi kontainer nyata memerlukan Docker daemon yang aktif dan image *runner* yang telah disiapkan.
- Pengaturan patch membatasi maksimal 5 berkas teks dengan total perubahan 64 KB di luar path sensitif (seperti workflow/secrets) dan memeriksa *symlink*.
- Validasi URL browser merupakan pertahanan berlapis (*defense in depth*) dan tidak menggantikan pembatasan jaringan di level sistem operasi. Selalu gunakan lingkungan *staging* serta akun uji khusus.

Dokumen perencanaan: [product plan](plans/PRODUCT_PLAN.md), [implementation roadmap](plans/IMPLEMENTATION_ROADMAP.md).
