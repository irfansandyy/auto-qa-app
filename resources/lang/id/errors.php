<?php

return [
    'home' => 'Kembali ke workspace',
    'help' => 'Buka bantuan',
    'back' => 'Kembali',
    'meta' => 'TRACE · HTTP :code',
    403 => [
        'title' => 'Akses ditolak',
        'description' => 'Akun Anda tidak dapat membuka halaman ini. Pastikan Anda masuk dengan akun yang benar atau minta akses ke pemilik proyek.',
    ],
    404 => [
        'title' => 'Halaman tidak ditemukan',
        'description' => 'Halaman mungkin sudah dipindahkan, atau proyek maupun run-nya sudah tidak ada. Periksa alamatnya atau kembali ke workspace.',
    ],
    419 => [
        'title' => 'Sesi kedaluwarsa',
        'description' => 'Halaman ini terbuka terlalu lama sehingga token keamanannya kedaluwarsa. Kembali, muat ulang halaman, lalu coba lagi.',
    ],
    429 => [
        'title' => 'Terlalu banyak permintaan',
        'description' => 'Anda mengirim banyak permintaan dalam waktu singkat. Tunggu sebentar, lalu coba lagi.',
    ],
    500 => [
        'title' => 'Terjadi kesalahan',
        'description' => 'TRACE mengalami kesalahan tak terduga saat memuat halaman ini. Proyek dan run Anda tetap aman. Coba lagi sebentar lagi.',
    ],
    503 => [
        'title' => 'Sedang dalam pemeliharaan',
        'description' => 'TRACE sedang diperbarui. Pengecekan yang berjalan akan dilanjutkan otomatis; silakan kembali beberapa menit lagi.',
    ],
];
