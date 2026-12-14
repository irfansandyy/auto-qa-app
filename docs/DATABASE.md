# Skema database

Dokumen ini menjelaskan tabel yang dipakai TRACE, relasinya, dan arti setiap kolom. Daftar kolom diambil dari database SQLite setelah `php artisan migrate`, jadi tipe yang tertulis adalah tipe SQLite. Di PostgreSQL atau MySQL nama tipenya bisa berbeda, tetapi kolom dan relasinya sama.

Jumlah tabel: **24** (dari migrasi di `database/migrations`).

## Daftar isi

- [Diagram relasi inti](#diagram-relasi-inti)
- [Alur data satu run](#alur-data-satu-run)
- [Inti aplikasi](#inti-aplikasi)
- [Akses dan audit repositori](#akses-dan-audit-repositori)
- [Role dan permission](#role-dan-permission)
- [Autentikasi](#autentikasi)
- [Infrastruktur Laravel](#infrastruktur-laravel)
- [Menjelajah database lokal](#menjelajah-database-lokal)

## Diagram relasi inti

Diagram berikut hanya memuat tabel inti aplikasi dan kolom kunci. Kolom lengkap ada di bagian per tabel.

```mermaid
erDiagram
    users {
        int id PK
        string name
        string email UK
    }
    projects {
        int id PK
        int user_id FK
        string name
        string slug UK
    }
    qa_runs {
        int id PK
        int project_id FK
        string status
        string request_id UK
        string diagnostic_id UK
    }
    run_steps {
        int id PK
        int run_id FK
    }
    findings {
        int id PK
        int run_id FK
        string title
        string severity
        string status
    }
    repair_candidates {
        int id PK
        int qa_run_id FK
    }
    project_qa_memories {
        int id PK
        int project_id FK
        int qa_run_id FK
        string title
    }
    qa_rules {
        string id PK
        string severity
        string title
    }
    repository_access_grants {
        int id PK
        int user_id FK
    }
    repository_audit_events {
        int id PK
        int project_id FK
        int actor_id FK
        string status
    }
    users ||--o{ projects : "user_id"
    projects ||--o{ qa_runs : "project_id"
    qa_runs ||--o{ run_steps : "run_id"
    qa_runs ||--o{ findings : "run_id"
    qa_runs ||--o{ repair_candidates : "qa_run_id"
    qa_runs ||--o{ project_qa_memories : "qa_run_id"
    projects ||--o{ project_qa_memories : "project_id"
    users ||--o{ repository_access_grants : "user_id"
    users ||--o{ repository_audit_events : "actor_id"
    projects ||--o{ repository_audit_events : "project_id"
```

## Alur data satu run

1. Pengguna membuat **project** (`projects.user_id` menunjuk ke `users`).
2. Menekan *Start check and fix* membuat baris **qa_runs** dengan status awal `queued`, lalu job dimasukkan ke tabel `jobs`.
3. Selama agen QA bekerja, setiap pemanggilan tool dan observasi disimpan di **run_steps**.
4. Setiap `report_bug` dan hasil rule yang gagal menjadi baris **findings**.
5. Pada mode *Check and fix*, patch yang disusun agen perbaikan disimpan di **repair_candidates** bersama hasil verifikasi Docker sandbox.
6. Branch, commit, dan pull request yang dibuat ke GitHub dicatat di **repository_audit_events**.
7. Ringkasan yang berguna untuk run berikutnya disimpan di **project_qa_memories**.

Menghapus sebuah proyek ikut menghapus run, langkah, temuan, dan kandidat perbaikannya bila foreign key memakai `cascade` (lihat kolom *On delete* di tabel relasi di bawah).

## Inti aplikasi

### `users`

**Akun pengguna.** Akun TRACE, preferensi tampilan dan bahasa, koneksi GitHub, serta pengaturan model AI per pengguna.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `name` | `varchar` | tidak | - | - |
| `email` | `varchar` | tidak | - | unik |
| `email_verified_at` | `datetime` | ya | - | - |
| `password` | `varchar` | tidak | - | - |
| `remember_token` | `varchar` | ya | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |
| `locale` | `varchar` | tidak | `en` | - |
| `theme` | `varchar` | tidak | `dark` | - |
| `model_provider` | `varchar` | tidak | `server_gemini` | - |
| `model_name` | `varchar` | ya | - | - |
| `model_base_url` | `varchar` | ya | - | - |
| `model_api_key` | `text` | ya | - | - |
| `github_id` | `integer` | ya | - | - |
| `github_login` | `varchar` | ya | - | - |
| `github_credentials` | `text` | ya | - | - |
| `profile_photo_path` | `varchar` | ya | - | - |
| `accent` | `varchar` | tidak | `teal` | - |

Indeks: `(email)` unik.

### `projects`

**Proyek.** Website yang diuji beserta repositori GitHub, kebijakan perbaikan, branch dasar, dan pengaturan run.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `user_id` | `integer` | tidak | - | FK → `users.id` |
| `name` | `varchar` | tidak | - | - |
| `repository_url` | `varchar` | ya | - | - |
| `website_url` | `varchar` | tidak | - | - |
| `target_mode` | `varchar` | tidak | `public` | - |
| `goal` | `text` | tidak | - | - |
| `expected_behavior` | `text` | tidak | - | - |
| `base_branch` | `varchar` | ya | - | - |
| `deployed_sha` | `varchar` | ya | - | - |
| `repair_policy` | `varchar` | tidak | `suggest_only` | - |
| `connection` | `text` | ya | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |
| `qa_sectors` | `text` | ya | - | - |
| `slug` | `varchar` | tidak | - | unik |
| `run_sequence` | `integer` | tidak | `0` | - |
| `run_preferences` | `text` | ya | - | - |
| `run_preferences_version` | `integer` | tidak | `0` | - |
| `website_test_account` | `text` | ya | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `user_id` | `users.id` | `cascade` |

Indeks: `(slug)` unik.

### `qa_runs`

**Run QA.** Satu kali pengujian: status, mode, commit sumber, ringkasan, hasil rule, verifikasi, dan pull request yang dibuat.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `project_id` | `integer` | tidak | - | FK → `projects.id` |
| `status` | `varchar` | tidak | `queued` | - |
| `goal` | `text` | tidak | - | - |
| `expected_behavior` | `text` | tidak | - | - |
| `base_sha` | `varchar` | ya | - | - |
| `patch_files` | `text` | ya | - | - |
| `verification` | `text` | ya | - | - |
| `report` | `text` | ya | - | - |
| `error` | `text` | ya | - | - |
| `pr_url` | `varchar` | ya | - | - |
| `started_at` | `datetime` | ya | - | - |
| `finished_at` | `datetime` | ya | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |
| `automatic` | `tinyint` | tidak | `0` | - |
| `advanced` | `tinyint` | tidak | `0` | - |
| `guidance` | `text` | ya | - | - |
| `qa_sectors` | `text` | ya | - | - |
| `run_mode` | `varchar` | ya | - | - |
| `publication_mode` | `varchar` | ya | - | - |
| `target_credentials` | `text` | ya | - | - |
| `allow_test_writes` | `tinyint` | tidak | `0` | - |
| `review_depth` | `varchar` | ya | - | - |
| `number` | `integer` | tidak | - | - |
| `request_id` | `varchar` | ya | - | unik |
| `diagnostic_id` | `varchar` | ya | - | unik |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `project_id` | `projects.id` | `cascade` |

Indeks: `(diagnostic_id)` unik; `(project_id, number)` unik; `(request_id)` unik; `(status)`.

### `run_steps`

**Langkah run.** Setiap langkah agen (navigasi, aksi, pemanggilan tool, berpikir) beserta durasi dan bukti. Sumber data bagian Model activity dan Run timeline.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `run_id` | `integer` | tidak | - | FK → `qa_runs.id` |
| `sequence` | `integer` | tidak | - | - |
| `kind` | `varchar` | tidak | - | - |
| `summary` | `text` | tidak | - | - |
| `data` | `text` | ya | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `run_id` | `qa_runs.id` | `cascade` |

Indeks: `(run_id, sequence)` unik.

### `findings`

**Temuan.** Bug atau masalah yang dilaporkan agen lewat `report_bug` atau pemeriksaan otomatis, lengkap dengan severity, sektor, langkah reproduksi, dan saran perbaikan.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `run_id` | `integer` | tidak | - | FK → `qa_runs.id` |
| `title` | `varchar` | tidak | - | - |
| `severity` | `varchar` | tidak | `medium` | - |
| `status` | `varchar` | tidak | `observed` | - |
| `expected` | `text` | tidak | - | - |
| `actual` | `text` | tidak | - | - |
| `evidence` | `text` | ya | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `run_id` | `qa_runs.id` | `cascade` |

### `repair_candidates`

**Kandidat perbaikan.** Patch yang disusun agen perbaikan: berkas yang berubah, digest isi kandidat, commit sumber, temuan yang ditangani, dan hasil verifikasi sandbox.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `qa_run_id` | `integer` | tidak | - | FK → `qa_runs.id` |
| `digest` | `varchar` | tidak | - | - |
| `source_sha` | `varchar` | tidak | - | - |
| `files` | `text` | tidak | - | - |
| `finding_ids` | `text` | tidak | - | - |
| `verification` | `text` | tidak | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `qa_run_id` | `qa_runs.id` | `cascade` |

Indeks: `(qa_run_id, digest)` unik.

### `project_qa_memories`

**Memori QA proyek.** Hasil run sebelumnya per commit (temuan, hasil perbaikan, dan tautan pull request) yang dibawa ke run berikutnya agar temuan yang sama tidak diulang.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `project_id` | `integer` | tidak | - | FK → `projects.id` |
| `qa_run_id` | `integer` | ya | - | FK → `qa_runs.id` |
| `commit_sha` | `varchar` | ya | - | - |
| `kind` | `varchar` | tidak | - | - |
| `scope_key` | `varchar` | tidak | - | - |
| `title` | `varchar` | tidak | - | - |
| `url` | `varchar` | ya | - | - |
| `sector` | `varchar` | ya | - | - |
| `finding_signature` | `varchar` | ya | - | - |
| `outcome` | `varchar` | tidak | - | - |
| `diagnosis_summary` | `text` | ya | - | - |
| `repair_status` | `varchar` | ya | - | - |
| `pr_url` | `varchar` | ya | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `qa_run_id` | `qa_runs.id` | `set null` |
| `project_id` | `projects.id` | `cascade` |

Indeks: `(project_id, commit_sha, outcome)`; `(project_id, scope_key)` unik.

### `qa_rules`

**Rule QA.** Katalog rule yang ditampilkan di halaman Rule Engine (sektor, severity, jenis eksekusi).

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `varchar` | tidak | - | PK |
| `sector` | `varchar` | tidak | - | - |
| `scope` | `varchar` | tidak | - | - |
| `severity` | `varchar` | tidak | - | - |
| `mode` | `varchar` | tidak | - | - |
| `title` | `varchar` | tidak | - | - |
| `check` | `text` | tidak | - | - |
| `remediation` | `text` | tidak | - | - |

Indeks: `(sector, id)`.

## Akses dan audit repositori

### `repository_access_grants`

**Akses repositori.** Izin pengguna terhadap repositori GitHub melalui instalasi GitHub App.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `user_id` | `integer` | tidak | - | FK → `users.id` |
| `repository` | `varchar` | tidak | - | - |
| `installation_id` | `integer` | ya | - | - |
| `can_read` | `tinyint` | tidak | `0` | - |
| `can_write` | `tinyint` | tidak | `0` | - |
| `app_permissions` | `text` | ya | - | - |
| `missing_permissions` | `text` | ya | - | - |
| `pending_permissions` | `text` | ya | - | - |
| `pending_permissions_update` | `tinyint` | tidak | `0` | - |
| `installation_url` | `varchar` | ya | - | - |
| `source` | `varchar` | tidak | `github` | - |
| `verified_at` | `datetime` | ya | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `user_id` | `users.id` | `cascade` |

Indeks: `(user_id, repository)` unik; `(user_id, source)`.

### `repository_audit_events`

**Audit repositori.** Jejak aksi tulis ke repositori (membuat branch, commit, pull request, merge).

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `project_id` | `integer` | tidak | - | FK → `projects.id` |
| `actor_id` | `integer` | ya | - | FK → `users.id` |
| `actor_name` | `varchar` | tidak | - | - |
| `repository` | `varchar` | tidak | - | - |
| `action` | `varchar` | tidak | - | - |
| `status` | `varchar` | tidak | - | - |
| `details` | `text` | tidak | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `actor_id` | `users.id` | `set null` |
| `project_id` | `projects.id` | `cascade` |

Indeks: `(project_id, repository, id)`.

## Role dan permission

### `roles`

**Role.** Daftar role (mis. admin, operator) dari spatie/laravel-permission.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `name` | `varchar` | tidak | - | - |
| `guard_name` | `varchar` | tidak | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Indeks: `(name, guard_name)` unik.

### `permissions`

**Permission.** Daftar permission dari paket spatie/laravel-permission.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `name` | `varchar` | tidak | - | - |
| `guard_name` | `varchar` | tidak | - | - |
| `created_at` | `datetime` | ya | - | - |
| `updated_at` | `datetime` | ya | - | - |

Indeks: `(name, guard_name)` unik.

### `model_has_roles`

**Role per model.** Relasi polimorfik model (pengguna) ke role.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `role_id` | `integer` | tidak | - | PK, FK → `roles.id` |
| `model_type` | `varchar` | tidak | - | PK |
| `model_id` | `integer` | tidak | - | PK |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `role_id` | `roles.id` | `cascade` |

Indeks: `(model_id, model_type)`.

### `model_has_permissions`

**Permission per model.** Relasi polimorfik model (pengguna) ke permission.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `permission_id` | `integer` | tidak | - | PK, FK → `permissions.id` |
| `model_type` | `varchar` | tidak | - | PK |
| `model_id` | `integer` | tidak | - | PK |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `permission_id` | `permissions.id` | `cascade` |

Indeks: `(model_id, model_type)`.

### `role_has_permissions`

**Permission per role.** Relasi role ke permission.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `permission_id` | `integer` | tidak | - | PK, FK → `permissions.id` |
| `role_id` | `integer` | tidak | - | PK, FK → `roles.id` |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `role_id` | `roles.id` | `cascade` |
| `permission_id` | `permissions.id` | `cascade` |

## Autentikasi

### `sessions`

**Sesi.** Sesi login pengguna (driver database).

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `varchar` | tidak | - | PK |
| `user_id` | `integer` | ya | - | - |
| `ip_address` | `varchar` | ya | - | - |
| `user_agent` | `text` | ya | - | - |
| `payload` | `text` | tidak | - | - |
| `last_activity` | `integer` | tidak | - | - |

Indeks: `(last_activity)`; `(user_id)`.

### `password_reset_codes`

**Kode reset password.** Kode sekali pakai untuk alur Lupa password.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `user_id` | `integer` | tidak | - | PK, FK → `users.id` |
| `request_id` | `varchar` | tidak | - | - |
| `code_digest` | `varchar` | ya | - | - |
| `attempts` | `integer` | tidak | `0` | - |
| `expires_at` | `datetime` | tidak | - | - |

Relasi:

| Kolom | Ke tabel | On delete |
|---|---|---|
| `user_id` | `users.id` | `cascade` |

### `password_reset_tokens`

**Token reset password.** Tabel bawaan Laravel untuk token reset password.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `email` | `varchar` | tidak | - | PK |
| `token` | `varchar` | tidak | - | - |
| `created_at` | `datetime` | ya | - | - |

## Infrastruktur Laravel

### `cache`

**Cache.** Penyimpanan cache Laravel.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `key` | `varchar` | tidak | - | PK |
| `value` | `text` | tidak | - | - |
| `expiration` | `integer` | tidak | - | - |

Indeks: `(expiration)`.

### `cache_locks`

**Kunci cache.** Atomic lock Laravel, dipakai agar satu run tidak diproses dua kali.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `key` | `varchar` | tidak | - | PK |
| `owner` | `varchar` | tidak | - | - |
| `expiration` | `integer` | tidak | - | - |

Indeks: `(expiration)`.

### `jobs`

**Antrean job.** Job antrean Laravel, misalnya eksekusi run QA.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `queue` | `varchar` | tidak | - | - |
| `payload` | `text` | tidak | - | - |
| `attempts` | `integer` | tidak | - | - |
| `reserved_at` | `integer` | ya | - | - |
| `available_at` | `integer` | tidak | - | - |
| `created_at` | `integer` | tidak | - | - |

Indeks: `(queue)`.

### `job_batches`

**Batch job.** Metadata batch job Laravel.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `varchar` | tidak | - | PK |
| `name` | `varchar` | tidak | - | - |
| `total_jobs` | `integer` | tidak | - | - |
| `pending_jobs` | `integer` | tidak | - | - |
| `failed_jobs` | `integer` | tidak | - | - |
| `failed_job_ids` | `text` | tidak | - | - |
| `options` | `text` | ya | - | - |
| `cancelled_at` | `integer` | ya | - | - |
| `created_at` | `integer` | tidak | - | - |
| `finished_at` | `integer` | ya | - | - |

### `failed_jobs`

**Job gagal.** Job antrean yang gagal beserta exception-nya.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `uuid` | `varchar` | tidak | - | unik |
| `connection` | `varchar` | tidak | - | - |
| `queue` | `varchar` | tidak | - | - |
| `payload` | `text` | tidak | - | - |
| `exception` | `text` | tidak | - | - |
| `failed_at` | `datetime` | tidak | `CURRENT_TIMESTAMP` | - |

Indeks: `(connection, queue, failed_at)`; `(uuid)` unik.

### `migrations`

**Migrasi.** Riwayat migrasi yang sudah dijalankan.

| Kolom | Tipe | Null | Bawaan | Kunci |
|---|---|---|---|---|
| `id` | `integer` | tidak | - | PK |
| `migration` | `varchar` | tidak | - | - |
| `batch` | `integer` | tidak | - | - |

## Menjelajah database lokal

Pada setup lokal bawaan (`DB_CONNECTION=sqlite`), database ada di `database/database.sqlite`. Beberapa cara melihat isinya:

```powershell
php artisan db:show                 # ringkasan koneksi dan ukuran tabel
php artisan db:table qa_runs        # kolom, indeks, dan foreign key satu tabel
php artisan migrate:status          # migrasi yang sudah/belum dijalankan
php artisan tinker                  # query interaktif, mis. App\Models\QaRun::latest()->first()
```

Jangan menyalin database produksi ke mesin lokal: tabel `users` dan `projects` berisi token dan kredensial uji yang terenkripsi dengan `APP_KEY` server.

## Lihat juga

- [AGENT_TOOLS.md](AGENT_TOOLS.md): tool agen yang menghasilkan isi `run_steps`, `findings`, dan `repair_candidates`.
- [ENV_REFERENCE.md](ENV_REFERENCE.md): variabel `DB_*` untuk memilih koneksi database.
