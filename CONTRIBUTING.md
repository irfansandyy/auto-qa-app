# Panduan Kontribusi

Terima kasih sudah ikut mengembangkan TRACE. Dokumen ini menjelaskan alur kerja tim: cara menyiapkan proyek, membuat branch, menulis commit, membuka pull request, dan hal-hal yang perlu dihindari.

Ringkasnya:

1. Buat branch baru dari `main` yang terbaru.
2. Kerjakan satu topik per branch, dengan commit kecil yang jelas.
3. Jalankan test lengkap dan Pint di laptop.
4. Buka pull request ke `main`, tunggu CI hijau, dan minta review.
5. Merge dengan **Create a merge commit**.

---

## 1. Menyiapkan proyek

- Panduan umum: bagian *Panduan Teknis* di [README](README.md).
- Windows: [docs/LOCAL_SETUP_WINDOWS.md](docs/LOCAL_SETUP_WINDOWS.md).
- Arti setiap variabel `.env`: [docs/ENV_REFERENCE.md](docs/ENV_REFERENCE.md).
- Jika ada error: [docs/TROUBLESHOOTING.md](docs/TROUBLESHOOTING.md).

Pastikan identitas git Anda memakai email yang terhubung ke akun GitHub, agar commit tercatat atas nama Anda:

```bash
git config user.name
git config user.email
```

---

## 2. Branch

**Jangan bekerja langsung di `main`.** Setiap push ke `main` menjalankan deploy otomatis ke server production (lihat [bagian 6](#6-merge-dan-deploy)).

Selalu mulai dari `main` yang terbaru:

```bash
git checkout main
git pull --ff-only
git checkout -b <jenis>/<topik-singkat>
```

Gunakan awalan yang sesuai dengan isi pekerjaan:

| Awalan | Untuk | Contoh |
|---|---|---|
| `feature/` atau `feat/` | Fitur baru | `feature/laporan-qa`, `feat/localhost-target-mode` |
| `fix/` | Perbaikan bug | `fix/windows-tests` |
| `docs/` | Dokumentasi | `docs/user-guide` |
| `test/` | Menambah atau memperbaiki test | `test/website-review` |
| `refactor/` | Merapikan kode tanpa mengubah perilaku | `refactor/dashboard-panels` |

Satu branch untuk satu topik. Pull request yang kecil dan terfokus lebih cepat ditinjau dan lebih mudah dibatalkan bila ada masalah.

---

## 3. Commit

Pesan commit mengikuti format [Conventional Commits](https://www.conventionalcommits.org/), seperti yang sudah dipakai di riwayat repositori:

```text
<jenis>(<cakupan opsional>): <ringkasan dalam bahasa Inggris, huruf kecil>

<penjelasan opsional: apa yang berubah dan mengapa>
```

| Jenis | Dipakai untuk |
|---|---|
| `feat` | Fitur baru |
| `fix` | Perbaikan bug |
| `docs` | Dokumentasi saja |
| `test` | Menambah atau memperbaiki test |
| `refactor` | Perubahan struktur kode tanpa mengubah perilaku |
| `style` | Format atau tampilan, tanpa mengubah logika |
| `ci` | Workflow GitHub Actions |
| `build` | Sistem build, dependensi, packaging |
| `chore` | Pekerjaan rutin lain |

Contoh dari riwayat proyek:

```text
feat(desktop): add TRACE webview client locked to production server
fix(ui): expand collapsible run sections when printing
test: make the test suite pass on Windows
docs: add Windows local setup guide
```

Pedoman:

- Ringkasan maksimal sekitar 72 karakter dan menjelaskan **apa** yang berubah.
- Satu commit untuk satu perubahan yang utuh. Hindari commit seperti `update` atau `fix` tanpa keterangan.
- Jangan mencampur perubahan format massal dengan perubahan logika dalam satu commit.

---

## 4. Sebelum membuka pull request

Jalankan di laptop:

```bash
php artisan test            # seluruh suite Laravel
vendor/bin/pint --test      # gaya kode PHP
npm run build               # bila mengubah resources/css atau resources/js
cd worker && npm test       # bila mengubah worker
```

CI hanya menjalankan sebagian kecil test (*smoke test*), jadi centang hijau di pull request **tidak** menjamin seluruh suite lulus. Detailnya ada di [docs/TESTING.md](docs/TESTING.md).

Periksa juga:

- **Test.** Perubahan perilaku disertai test baru atau test yang diperbarui.
- **Terjemahan.** Teks antarmuka ditulis di `resources/lang/en` **dan** `resources/lang/id` dengan key yang sama. Tidak ada test yang memeriksa kelengkapan key, jadi periksa manual.
- **Migrasi.** Perubahan struktur database dibuat sebagai migrasi baru. Jangan mengubah migrasi yang sudah ada di `main`, karena server production sudah menjalankannya.
- **Variabel `.env` baru.** Tambahkan ke `.env.example` (dan `.env.production.example` bila dipakai di server), lalu jelaskan di [docs/ENV_REFERENCE.md](docs/ENV_REFERENCE.md).
- **Rahasia.** Tidak ada `.env`, API key, token, atau file kunci `.pem` yang ikut ter-commit. CI menolak repositori yang melacak `.env`, `.env.production`, atau `.env.backup`.
- **Celah keamanan.** Jangan dilaporkan lewat issue publik. Ikuti [SECURITY.md](SECURITY.md).

### Menambah file di folder `docs/`

Folder `/docs` tercantum di `.gitignore`, tetapi file-file di dalamnya tetap dilacak git. File **baru** di folder itu harus ditambahkan dengan `-f`:

```bash
git add -f docs/NAMA_FILE.md
```

File yang sudah dilacak cukup di-`git add` seperti biasa.

---

## 5. Pull request

1. Push branch:

   ```bash
   git push -u origin <nama-branch>
   ```

2. Buka `https://github.com/irfansandyy/auto-qa-app/compare/main...<nama-branch>` dan klik **Create pull request**.
3. Judul mengikuti format commit, misalnya `docs: add testing and contribution guides`.
4. Deskripsi berisi:
   - **Ringkasan:** apa yang berubah dan mengapa.
   - **Pengujian:** perintah yang dijalankan beserta hasilnya.
   - **Catatan:** risiko, langkah migrasi, atau variabel `.env` baru, bila ada.
5. Tunggu job **Quick tests** berstatus hijau.
6. Minta review dari anggota tim lain di bagian **Reviewers**.

Bila `main` berubah selama pull request terbuka dan terjadi konflik, perbarui branch Anda:

```bash
git checkout <nama-branch>
git fetch origin
git merge origin/main
# selesaikan konflik, jalankan test lagi, lalu:
git push
```

---

## 6. Merge dan deploy

- Gunakan **Create a merge commit** (panah ▾ di sebelah tombol merge). Cara ini menjaga setiap commit tetap tercatat terpisah atas nama penulisnya, sama seperti pull request sebelumnya di repositori ini.
- Setelah merge, job **Deploy to Azure** berjalan otomatis dan memperbarui server production. Pastikan perubahan sudah diuji sebelum merge.
- Setelah merge, hapus branch dan perbarui laptop Anda:

  ```bash
  git checkout main
  git pull --ff-only
  git branch -d <nama-branch>
  ```

### Hal yang harus dihindari

- **Push langsung ke `main`.** Setiap push memicu deploy production tanpa review.
- **Force push ke `main`.** Menulis ulang riwayat membuat clone anggota tim lain tidak sinkron dan memicu deploy ulang. Bila benar-benar terpaksa, koordinasikan dulu dengan seluruh tim, lalu minta semua anggota menjalankan `git fetch origin` dan `git reset --hard origin/main` di branch `main` mereka.
- **Merapikan format seluruh proyek** dalam pull request fitur. Pisahkan ke pull request sendiri setelah disepakati tim.

---

## 7. Melaporkan bug dan mengusulkan fitur

Buka issue di tab **Issues** dengan isi:

- **Bug:** langkah untuk mereproduksi, hasil yang diharapkan, hasil yang terjadi, versi atau commit, sistem operasi, dan potongan log yang relevan. Hapus API key, token, dan data pribadi dari log sebelum ditempel.
- **Fitur:** masalah yang ingin diselesaikan, usulan solusi, dan alternatif yang sudah dipertimbangkan.

---

## 8. Struktur proyek singkat

| Folder | Isi |
|---|---|
| `app/Services` | Logika utama: agen QA, klien model, GitHub App, sandbox, laporan |
| `app/Livewire` | Komponen dashboard dan workspace repositori |
| `app/Jobs` | Job antrean, termasuk `ExecuteQaRun` untuk setiap run QA |
| `resources/views` | Tampilan Blade |
| `resources/lang/en`, `resources/lang/id` | Teks antarmuka dua bahasa |
| `worker/` | Browser worker Node.js + Playwright |
| `desktop/` | Aplikasi desktop Electron (lihat [desktop/README.md](desktop/README.md)) |
| `deploy/` | Skrip dan konfigurasi deploy ke Azure |
| `docs/` | Dokumentasi teknis |
| `tests/` | Test PHPUnit dan fixture |
