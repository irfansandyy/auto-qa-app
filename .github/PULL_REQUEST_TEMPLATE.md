## Ringkasan

<!-- Apa yang berubah dan mengapa. Tautkan issue terkait, misalnya "Closes #12". -->

## Jenis perubahan

- [ ] Fitur baru (`feat`)
- [ ] Perbaikan bug (`fix`)
- [ ] Dokumentasi (`docs`)
- [ ] Test (`test`)
- [ ] Refactor tanpa mengubah perilaku (`refactor`)
- [ ] Lainnya:

## Pengujian

<!-- Perintah yang dijalankan beserta hasilnya. CI hanya menjalankan smoke test, jadi jalankan test lengkap di laptop. -->

- [ ] `php artisan test`
- [ ] `vendor/bin/pint --test`
- [ ] `npm test` di `worker/` (bila mengubah worker)
- [ ] `npm run build` (bila mengubah `resources/css` atau `resources/js`)

## Daftar periksa

- [ ] Teks antarmuka ditambahkan di `resources/lang/en` **dan** `resources/lang/id`.
- [ ] Perubahan database dibuat sebagai migrasi baru (migrasi lama tidak diubah).
- [ ] Variabel `.env` baru ditambahkan ke `.env.example` dan dijelaskan di `docs/ENV_REFERENCE.md`.
- [ ] Tidak ada `.env`, API key, token, atau file `.pem` yang ikut ter-commit.
- [ ] `CHANGELOG.md` diperbarui di bagian **Belum dirilis**.

## Catatan untuk reviewer

<!-- Risiko, langkah setelah deploy, screenshot perubahan tampilan, atau hal yang perlu diperhatikan. Hapus bila tidak ada. -->

> Merge ke `main` langsung menjalankan deploy ke server production.
