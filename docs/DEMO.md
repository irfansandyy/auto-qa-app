# Skenario Demo: Toko Nusantara

Panduan ini memakai website contoh **Toko Nusantara** ([Pr4dh1pt4/Trace-dummy-shop](https://github.com/Pr4dh1pt4/Trace-dummy-shop)) untuk menunjukkan cara TRACE menemukan bug. Website ini adalah toko online kecil berbasis Laravel yang **sengaja diberi tiga bug**, sehingga hasil pengujian bisa dibandingkan dengan jawaban yang sudah diketahui.

Cocok untuk:

- mencoba TRACE pertama kali setelah setup;
- demo di depan dosen, pembimbing, atau tim;
- memeriksa bahwa perubahan pada TRACE tidak menurunkan kemampuan menemukan bug.

Sebelum mulai, TRACE harus sudah berjalan dan terhubung ke model AI. Lihat [LOCAL_SETUP_WINDOWS.md](LOCAL_SETUP_WINDOWS.md) atau bagian *Panduan Teknis* di [README](../README.md).

---

## 1. Isi website contoh

| Halaman | URL | Fungsi |
|---|---|---|
| Daftar produk | `/` | Menampilkan 6 produk dan kotak pencarian (`/?q=kata`) |
| Detail produk | `/products/{id}` | Harga dan form "Tambah ke keranjang" dengan jumlah 1–20 |
| Keranjang | `/cart` | Daftar produk, subtotal per baris, total, dan form checkout |
| Checkout | `POST /checkout` | Membuat pesanan dari nama dan alamat penerima |

Data produk disimpan statis di `app/Support/Catalog.php`, jadi website tidak butuh seeding database.

## 2. Bug yang ditanam

| # | Bug | Cara memicu | Yang terjadi | Lokasi di kode |
|---|---|---|---|---|
| 1 | Pencarian tanpa hasil langsung error | Cari kata yang tidak ada, misalnya `xyz` | **HTTP 500** | `app/Http/Controllers/ShopController.php`, `index()` |
| 2 | Total keranjang mengabaikan jumlah barang | Tambahkan *Teh Melati Premium* sebanyak 3 | Subtotal **Rp 96.000**, tetapi total **Rp 32.000** | `app/Http/Controllers/CartController.php`, `index()` |
| 3 | Checkout selalu gagal | Isi nama dan alamat, klik **Buat pesanan** | **HTTP 500**, karena view memakai `$order` padahal controller mengirim `$summary` | `app/Http/Controllers/CartController.php`, `checkout()` |

Setiap bug ditandai komentar `// BUG #n` di kodenya.

Test bawaan di `tests/Feature/ShopTest.php` sengaja hanya menguji bagian yang benar, sehingga **test tetap lulus walaupun bug ada**. Kondisi ini dibutuhkan oleh mode perbaikan TRACE: suite asli harus lulus, lalu TRACE menambahkan test regresi baru yang gagal sebelum perbaikan dan lulus setelahnya.

## 3. Menjalankan website contoh

```powershell
git clone https://github.com/Pr4dh1pt4/Trace-dummy-shop.git
cd Trace-dummy-shop
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File database\database.sqlite
php artisan migrate
php artisan serve --host=127.0.0.1 --port=8080
```

Buka [http://127.0.0.1:8080](http://127.0.0.1:8080) dan coba ketiga bug secara manual agar Anda tahu hasil yang benar.

## 4. Menghubungkan ke TRACE melalui tunnel

Website lokal diuji melalui Cloudflare quick tunnel. Di terminal lain:

```powershell
cloudflared tunnel --url http://localhost:8080
```

Salin URL `https://<nama-acak>.trycloudflare.com` yang dicetak. Biarkan `cloudflared` dan `php artisan serve` tetap berjalan selama demo.

## 5. Membuat proyek dan menjalankan pengujian

1. Di TRACE, buat proyek baru:
   - **Project name:** `Toko Nusantara (demo)`
   - **Where is your website?:** *Local Website (Cloudflare Tunnel)*
   - **Website URL:** URL `trycloudflare.com` dari langkah 4
   - **GitHub repository:** kosongkan untuk demo pengecekan saja
   - **Repair policy:** *Checks only*
2. Di bagian **QA sectors**, pastikan minimal *Interface*, *User experience*, dan *Backend logic* aktif. Ketiganya memakai browser; *Backend logic* mencakup kegagalan HTTP seperti bug #1 dan #3.
3. Isi **Run guidance** dengan perilaku yang diharapkan. Semakin spesifik, semakin besar peluang bug #2 ditemukan:

   ```text
   Pengunjung bisa mencari produk, menambah produk ke keranjang, dan checkout.
   - Mencari kata yang tidak ada (misalnya "xyz") menampilkan daftar kosong, bukan error.
   - Total keranjang harus sama dengan jumlah semua subtotal (harga × jumlah).
     Coba tambahkan "Teh Melati Premium" sebanyak 3 lalu buka keranjang.
   - Checkout dengan nama dan alamat menampilkan halaman konfirmasi pesanan.
   ```

4. Pilih **Review depth** *Standard*, lalu mulai run dengan mode **Checks only**.

## 6. Hasil yang diharapkan

| Bug | Peluang ditemukan | Bentuk temuan |
|---|---|---|
| #1 Pencarian | Tinggi, bila agen mencoba pencarian tanpa hasil | Kegagalan HTTP 500 dengan screenshot |
| #3 Checkout | Tinggi, bila agen menyelesaikan checkout | Kegagalan HTTP 500 dengan screenshot |
| #2 Total keranjang | Sedang; bergantung pada run guidance dan kemampuan model | Perilaku yang diharapkan tidak terlihat: total tidak sama dengan jumlah subtotal |

Agen AI memilih langkahnya sendiri, jadi hasil tiap run bisa berbeda. Jika sebuah bug terlewat:

- perjelas run guidance dengan langkah yang memicu bug;
- jalankan ulang dengan kedalaman *Extended*;
- gunakan model yang lebih besar (misalnya Gemini) daripada model lokal kecil.

Selain ketiga bug di atas, TRACE dapat melaporkan temuan tambahan seperti tidak adanya header keamanan (HSTS, CSP) atau catatan aksesibilitas. Temuan ini benar untuk website contoh yang sederhana, tetapi bukan bagian dari bug yang ditanam.

## 7. Demo perbaikan otomatis (opsional)

Mode **Check and fix** membuat perbaikan, memverifikasinya di sandbox, lalu membuka draft pull request ke repositori website. Syaratnya:

1. Fork atau salin repositori Trace-dummy-shop ke akun Anda, karena TRACE butuh izin tulis untuk membuat branch dan pull request.
2. Pasang GitHub App TRACE pada repositori tersebut ([GITHUB_SETUP.md](GITHUB_SETUP.md)).
3. Siapkan sandbox Docker dan runner ([REPAIR_RUNNER.md](REPAIR_RUNNER.md)).
4. Di proyek, isi **GitHub repository** dan pilih **Repair policy** *QA and repair*.
5. Di bagian **Source version and branch**, isi **Deployed commit SHA** dengan SHA 40 karakter dari versi yang sedang dijalankan, agar TRACE memperbaiki kode yang sama dengan yang diuji:

   ```powershell
   git rev-parse HEAD
   ```

Hasil yang diharapkan untuk bug #3: perubahan kecil pada `CartController::checkout()` atau view `checkout.blade.php` agar nama variabel cocok, ditambah satu test regresi baru di `tests/Feature`.

## 8. Mengembalikan website ke kondisi awal

Setelah mencoba perbaikan, kembalikan repositori lokal agar bug muncul lagi untuk demo berikutnya:

```powershell
git checkout main
git reset --hard origin/main
```

Perintah ini menghapus perubahan lokal yang belum di-commit di repositori **Trace-dummy-shop**. Jangan jalankan di repositori TRACE.
