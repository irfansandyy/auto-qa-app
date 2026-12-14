# Panduan Testing

TRACE punya tiga kelompok test yang berdiri sendiri:

| Kelompok | Lokasi | Alat | Perintah |
|---|---|---|---|
| Aplikasi Laravel | `tests/Unit`, `tests/Feature` | PHPUnit | `php artisan test` |
| Browser worker | `worker/test` | `node --test` | `npm test` di folder `worker` |
| Skrip deploy | `deploy/test_*.py` | `unittest` Python | `python3 -m unittest discover -s deploy -p "test_*.py"` |

Aplikasi desktop di folder [`desktop/`](../desktop) punya test sendiri; lihat [desktop/README.md](../desktop/README.md).

---

## 1. Menjalankan test Laravel

```powershell
php artisan test
```

Atau gunakan `composer test`, yang membersihkan cache konfigurasi terlebih dulu lalu menjalankan test. Pakai cara ini bila test gagal karena konfigurasi lama yang ter-cache.

Contoh lain:

```powershell
php artisan test --compact                          # ringkasan singkat
php artisan test tests/Unit/RepositoryDiffTest.php  # satu file
php artisan test --filter=test_redact               # nama test yang cocok
php artisan test --testsuite=Unit                   # satu suite saja
```

### Lingkungan test

[`phpunit.xml`](../phpunit.xml) mengganti beberapa nilai `.env` saat test berjalan, sehingga test **tidak menyentuh** database, antrean, atau email asli:

| Variabel | Nilai saat test | Akibatnya |
|---|---|---|
| `DB_CONNECTION` / `DB_DATABASE` | `sqlite` / `:memory:` | Database dibuat di memori dan hilang setelah test. |
| `QUEUE_CONNECTION` | `sync` | Job langsung dijalankan, tidak masuk antrean. |
| `CACHE_STORE`, `SESSION_DRIVER` | `array` | Cache dan sesi hanya di memori. |
| `MAIL_MAILER` | `array` | Email tidak dikirim. |
| `BCRYPT_ROUNDS` | `4` | Hashing kata sandi lebih cepat. |
| `AUTOQA_SANDBOX_MODE` | `auto` | Sandbox memilih Docker atau lokal sesuai ketersediaan. |
| `AUTOQA_MASTER_PLANNER` | `false` | Perencana skenario dimatikan agar hasil test dapat diprediksi. |
| `AUTOQA_BROWSER_MIN_ACTIONS` | `0` | Tinjauan browser tidak menunggu jumlah aksi minimum. |

Variabel lain tetap dibaca dari `.env` Anda. Test yang bergantung pada nilai tertentu sebaiknya mengaturnya sendiri dengan `config()->set(...)` atau `config([...])`.

### Hasil yang diharapkan

Seluruh suite seharusnya lulus. Beberapa test sengaja **dilewati** (*skipped*) bila lingkungannya tidak mendukung, misalnya:

- membutuhkan Docker yang sedang berjalan;
- membutuhkan path sandbox gaya POSIX (tidak tersedia di Windows);
- membutuhkan izin membuat symlink (Windows tanpa Developer Mode).

Test yang dilewati bukan kegagalan. Pesan alasannya terlihat bila test dijalankan tanpa `--compact`.

---

## 2. Menulis test Laravel

### Unit atau Feature?

- **`tests/Unit`** untuk class yang bisa diuji sendiri: pengolah teks, parser, validasi, penghitung diff. Jika class tidak memakai fasilitas Laravel (facade, `config()`, `__()`), turunkan dari `PHPUnit\Framework\TestCase` agar test lebih cepat. Jika memakai, turunkan dari `Tests\TestCase`.
- **`tests/Feature`** untuk alur yang melibatkan HTTP, database, Livewire, job, atau beberapa service sekaligus. Turunkan dari `Tests\TestCase`.

### Penamaan

- Nama file sama dengan class yang diuji ditambah `Test`, misalnya `GuidedRunInput` → `GuidedRunInputTest.php`.
- Nama method mendeskripsikan perilaku dalam bentuk kalimat: `test_a_blank_password_keeps_the_previously_saved_one`. Hindari nama seperti `test_1` atau `test_works`.

### Pola yang dipakai di proyek ini

**Database.** Feature test yang membuat data memakai trait `RefreshDatabase` dan factory:

```php
use Illuminate\Foundation\Testing\RefreshDatabase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sees_the_project(): void
    {
        $operator = User::factory()->create();
        $project = Project::factory()->for($operator)->create();

        $this->actingAs($operator)->get(route('dashboard'))->assertOk();
    }
}
```

**Jangan memanggil layanan luar sungguhan.** Test tidak boleh menghubungi GitHub, Google, atau model AI. Gunakan fake dan blokir permintaan yang tidak terduga:

```php
use Illuminate\Support\Facades\Http;

Http::preventStrayRequests();
Http::fake([
    'api.github.com/repos/*' => Http::response(['default_branch' => 'main'], 200),
]);
```

Fake lain yang dipakai: `Queue::fake()`, `Process::fake()` (untuk perintah Docker), `Mail::fake()`, dan `Storage::fake()`.

**Livewire.** Komponen diuji dengan `Livewire::test(...)` atau lewat permintaan HTTP biasa.

**Data provider.** Untuk banyak kasus dengan pola yang sama, gunakan atribut `#[DataProvider('nama')]` daripada menyalin test.

**File sementara.** Buat di `sys_get_temp_dir()` dan hapus di `tearDown()` atau blok `finally`, agar test tidak meninggalkan sampah.

**Fitur yang tidak tersedia di semua OS.** Lewati test dengan alasan yang jelas, jangan biarkan gagal:

```php
if (PHP_OS_FAMILY === 'Windows') {
    $this->markTestSkipped('sandbox_workspace_root requires a POSIX absolute path.');
}
```

### Test yang menjaga dokumentasi

Beberapa test memastikan dokumentasi tidak tertinggal dari kode. Jika salah satunya gagal setelah Anda mengubah kode, perbarui dokumennya di commit yang sama:

| Test | Yang diperiksa | Dokumen yang harus diperbarui |
|---|---|---|
| `tests/Unit/AgentToolDeclarationsTest.php` | Nama tool agen, parameter wajib, enum `interact`, dan larangan mengisi field password | [AGENT_TOOLS.md](AGENT_TOOLS.md) |
| `tests/Feature/DatabaseSchemaTest.php` | Foreign key, aturan *on delete*, dan kolom tabel inti | [DATABASE.md](DATABASE.md) |
| `tests/Feature/TranslationParityTest.php` | Setiap kunci English punya padanan Bahasa Indonesia dengan placeholder yang sama | `resources/lang/id/*.php` |

Contoh: menambah kolom baru di `qa_runs` membuat `DatabaseSchemaTest` gagal sampai kolom itu ditambahkan ke tabel `qa_runs` di [DATABASE.md](DATABASE.md). Menambah teks baru di `resources/lang/en/ui.php` membuat `TranslationParityTest` gagal sampai terjemahannya ditambahkan ke `resources/lang/id/ui.php`.

Menjalankan ketiganya sekaligus:

```powershell
php artisan test tests/Unit/AgentToolDeclarationsTest.php tests/Feature/DatabaseSchemaTest.php tests/Feature/TranslationParityTest.php
```

### Fixture

[`tests/Fixtures/repair-demo`](../tests/Fixtures/repair-demo) adalah proyek Laravel kecil yang dipakai test alur perbaikan. Ubah dengan hati-hati: test perbaikan bergantung pada isi file-file di sana.

---

## 3. Test browser worker

```powershell
cd worker
npm test
```

Test memakai test runner bawaan Node (`node --test`) dan tidak membutuhkan Laravel.

- `policy.test.mjs`: aturan URL target dan origin localhost.
- `browser.test.mjs`: sesi browser, batas sesi bersamaan, pemblokiran aset privat dan redirect lintas origin, screenshot, dan log.
- `server.test.mjs`: server HTTP worker dan proses startup.
- `gemini.test.mjs`: giliran model Gemini yang dijalankan worker.
- `frontend.test.mjs`: ringkasan temuan UI/UX per viewport, penilaian header keamanan (HSTS, CSP, X-Frame-Options, nosniff), dan ringkasan performa halaman. Tidak membutuhkan browser.
- `browser.integration.test.mjs`: membuka Chromium sungguhan. Dilewati kecuali `AUTOQA_REAL_BROWSER_TEST` diaktifkan.

> **Catatan Windows:** test startup di `server.test.mjs` menautkan folder `node_modules` ke folder sementara. Di Windows tautan itu dibuat sebagai *junction*, sehingga tidak membutuhkan Developer Mode atau hak administrator.

---

## 4. Test skrip deploy

```bash
PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s deploy -p "test_*.py"
```

Menguji skrip di folder [`deploy/`](../deploy) (`test_deploy.py`, `test_sync_env.py`). Membutuhkan Python 3.

---

## 5. Gaya kode

Proyek memakai [Laravel Pint](https://laravel.com/docs/pint):

```powershell
vendor\bin\pint --test                       # cek tanpa mengubah
vendor\bin\pint --dirty                      # rapikan file yang berubah (belum di-commit)
vendor\bin\pint tests\Unit\ContohTest.php    # rapikan file tertentu
```

Rapikan hanya file yang Anda ubah. Menjalankan Pint ke seluruh proyek bisa mengubah banyak file sekaligus dan menimbulkan konflik dengan pekerjaan anggota tim lain.

---

## 6. Apa yang dijalankan CI

Workflow [`.github/workflows/auto-qa.yml`](../.github/workflows/auto-qa.yml) berjalan pada setiap pull request ke `main` dan setiap push ke `main`. Job **Quick tests** hanya menjalankan **smoke test** dengan batas waktu sekitar satu menit:

- `tests/Feature/AuthTest.php`
- `tests/Feature/PasswordResetTest.php`
- `tests/Feature/DashboardTest.php`
- `tests/Feature/QaSectorsTest.php`
- `tests/Feature/RepositoryWorkspaceTest.php`
- `tests/Unit/GitHubAppClientTest.php`
- `worker/test/browser.test.mjs` dan `worker/test/policy.test.mjs`
- test Python di `deploy/`

CI juga memastikan `.env`, `.env.production`, dan `.env.backup` tidak ikut ter-commit.

**Karena CI tidak menjalankan seluruh suite, jalankan `php artisan test` secara lengkap di laptop sebelum membuat pull request.** Centang hijau di pull request hanya berarti smoke test lulus.

Setelah pull request di-merge, job **Deploy to Azure** berjalan dan memperbarui server production.

---

## 7. Daftar periksa sebelum pull request

- [ ] `php artisan test` lulus (test yang dilewati boleh).
- [ ] `npm test` di `worker/` lulus, bila Anda mengubah worker.
- [ ] `vendor\bin\pint --test` lulus untuk file yang Anda ubah.
- [ ] `npm run build` berhasil, bila Anda mengubah `resources/css` atau `resources/js`.
- [ ] Perubahan perilaku disertai test baru atau test yang diperbarui.
- [ ] Teks antarmuka baru punya terjemahan English dan Bahasa Indonesia.
- [ ] Perubahan tool agen atau migrasi database juga diperbarui di `docs/AGENT_TOOLS.md` atau `docs/DATABASE.md`.
- [ ] Tidak ada `.env`, API key, atau file kunci `.pem` yang ikut ter-commit.
