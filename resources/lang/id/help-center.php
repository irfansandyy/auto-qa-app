<?php

return [
    'title' => 'Bantuan & Dokumentasi',
    'subtitle' => 'Panduan mengatur proyek, menjalankan pengujian QA otomatis dan terpandu, memverifikasi perbaikan, serta memublikasikan pull request.',
    'topics_label' => 'Topik bantuan',
    'search_label' => 'Filter topik bantuan',
    'search_placeholder' => 'Cari topik (mis. akun uji, sandbox, pull request, GitHub)…',
    'no_matches' => 'Tidak ada topik bantuan yang cocok dengan pencarian tersebut.',
    'open_github_guide' => 'Buka panduan visual GitHub App',
    'open_settings' => 'Buka Pengaturan',
    'open_rules' => 'Buka Aturan QA',
    'topics' => [
        'getting-started' => [
            'title' => 'Memulai',
            'summary' => 'Cara kerja TRACE mengamati situs, menautkan commit sumber, memverifikasi perbaikan di sandbox, dan mengelola pull request.',
            'sections' => [
                [
                    'heading' => 'Alur kerja TRACE dari awal hingga akhir',
                    'steps' => [
                        ['title' => '1. Daftarkan proyek', 'body' => 'Tambahkan URL situs target (publik atau staging lokal) dan hubungkan repositori GitHub beserta branch utama secara opsional.'],
                        ['title' => '2. Atur fokus QA & pengaturan pengujian', 'body' => 'Pilih Hanya pemeriksaan atau Uji dan perbaiki, tentukan kedalaman Standar atau Mendalam, pilih sektor aturan QA, serta isi Arahan pengujian atau akun uji situs bila diperlukan.'],
                        ['title' => '3. Observasi di browser terisolasi', 'body' => 'TRACE menjalankan worker Playwright terisolasi pada tampilan desktop dan ponsel untuk menangkap error konsol/jaringan, masalah tata letak/aksesibilitas, tangkapan layar, dan bukti aturan.'],
                        ['title' => '4. Diagnosis, perbaikan & verifikasi sandbox', 'body' => 'Saat mode Uji dan perbaiki aktif dengan repositori dan model terhubung, TRACE memeriksa revisi kode yang tepat, menyiapkan perubahan, lalu menjalankan pengujian/lint/build/HTTP di sandbox terisolasi.'],
                        ['title' => '5. Tinjau perubahan & publikasikan PR', 'body' => 'Periksa setiap diff berkas dan hasil verifikasi di tab Perubahan sebelum membuat draf PR, membuka PR, atau menggabungkannya ke repositori.'],
                    ],
                ],
                [
                    'heading' => 'Navigasi ruang kerja',
                    'items' => [
                        ['term' => 'Pengujian (Runs)', 'detail' => 'Mulai pengujian QA, pantau progres langsung, dan tinjau ringkasan laporan, temuan, tangkapan layar, verifikasi, serta linimasa.'],
                        ['term' => 'Perubahan (Changes)', 'detail' => 'Tinjau diff berkas yang diusulkan, bandingkan kandidat perbaikan, pilih berkas yang disertakan, lalu publikasikan atau gabungkan pull request.'],
                        ['term' => 'Aturan (Rules)', 'detail' => 'Jelajahi katalog aturan QA dan tentukan sektor atau aturan yang diprioritaskan TRACE.'],
                        ['term' => 'Berkas & Git', 'detail' => 'Lihat berkas sumber repositori, riwayat commit, dan daftar branch langsung di dalam TRACE.'],
                        ['term' => 'Pull request', 'detail' => 'Tinjau PR draf, terbuka, dan tergabung yang dibuat TRACE, tandai siap ditinjau, atau gabungkan setelah pemeriksaan lulus.'],
                        ['term' => 'Pengaturan', 'detail' => 'Atur penyedia model AI, akun & izin GitHub, bahasa, tema terang/gelap, warna aksen, dan foto profil.'],
                    ],
                ],
            ],
        ],
        'run-setup' => [
            'title' => 'Pengaturan & mode pengujian',
            'summary' => 'Memilih Hanya pemeriksaan vs Uji dan perbaiki, kedalaman peninjauan, Arahan pengujian, fokus QA, dan preferensi tersimpan.',
            'sections' => [
                [
                    'heading' => 'Mode pengujian',
                    'items' => [
                        ['term' => 'Hanya pemeriksaan', 'detail' => 'Memeriksa situs web dan repositori sumber tanpa mengusulkan perubahan kode atau membuat pull request. Cocok untuk audit aman pada produksi maupun staging.'],
                        ['term' => 'Uji dan perbaiki', 'detail' => 'Menjalankan pemeriksaan QA yang sama, lalu mendiagnosis temuan pada revisi repositori resmi, menyiapkan perbaikan kode, dan memverifikasinya di sandbox terisolasi sebelum publikasi PR.'],
                    ],
                ],
                [
                    'heading' => 'Kedalaman peninjauan',
                    'items' => [
                        ['term' => 'Standar', 'detail' => 'Pemeriksaan cepat untuk halaman utama, pemeriksaan browser inti, serta sinyal sumber/dependensi utama (biasanya 1–2 menit).'],
                        ['term' => 'Mendalam', 'detail' => 'Penjelajahan lebih luas dan audit sektor lebih rinci di desktop serta ponsel beserta verifikasi menyeluruh (biasanya 2–6 menit).'],
                    ],
                ],
                [
                    'heading' => 'Arahan pengujian & pembuatan prompt',
                    'paragraphs' => [
                        'Kosongkan Arahan pengujian agar TRACE memilih halaman dan pemeriksaan secara otomatis berdasarkan fokus QA. Isi arahan khusus bila ingin memprioritaskan alur tertentu (misalnya pencarian, pengurutan, checkout, atau tata letak ponsel).',
                        'Klik Buat prompt saat kolom kosong untuk menyusun arahan QA terstruktur. Nilai rahasia yang cocok dengan akun uji akan otomatis disensor sebelum disimpan.',
                    ],
                ],
                [
                    'heading' => 'Preferensi tersimpan & Atur ulang',
                    'paragraphs' => [
                        'Mode pengujian, mode publikasi, kedalaman peninjauan, Arahan pengujian, fokus QA, dan opsi Izinkan perubahan data uji disimpan otomatis per proyek dan tetap bertahan di pengujian berikutnya.',
                        'Gunakan Atur ulang pengaturan kapan saja untuk mengembalikan proyek ke pengaturan bawaan.',
                    ],
                ],
            ],
        ],
        'test-accounts' => [
            'title' => 'Akun uji situs & keamanan data',
            'summary' => 'Masuk ke halaman terautentikasi secara aman dengan akun tersimpan atau sementara, kolom khusus, dan izin perubahan data uji.',
            'sections' => [
                [
                    'heading' => 'Akun tersimpan vs sementara',
                    'items' => [
                        ['term' => 'Gunakan akun tersimpan', 'detail' => 'Menyimpan kredensial uji terenkripsi pada proyek agar tidak perlu diisi ulang setiap pengujian. Kata sandi dan kolom rahasia tidak pernah ditampilkan kembali dalam teks biasa.'],
                        ['term' => 'Gunakan akun sementara', 'detail' => 'Hanya dipakai untuk satu pengujian dan langsung dikosongkan dari formulir setelah pengujian masuk antrean.'],
                        ['term' => 'Email atau username', 'detail' => 'TRACE dapat masuk menggunakan email, username, atau keduanya. Kosongkan kolom yang tidak dipakai formulir masuk.'],
                        ['term' => 'Kolom masuk tambahan', 'detail' => 'Tambahkan kolom ekstra (seperti Workspace ID, Tenant, atau OTP/PIN) dengan tipe Teks atau Rahasia. Label seperti password, token, secret, atau API key otomatis ditetapkan sebagai Rahasia.'],
                    ],
                ],
                [
                    'heading' => 'Izinkan perubahan yang diminta pada data uji',
                    'paragraphs' => [
                        'Secara bawaan, TRACE menghindari pengiriman formulir yang mengubah data selama pengujian browser. Aktifkan opsi ini bila ingin skenario terpandu menguji pembuatan, pembaruan, atau perubahan status data pada akun uji khusus.',
                        'Opsi ini memerlukan akun uji, disimpan otomatis per proyek, dan otomatis dimatikan kembali jika akun uji tersimpan dihapus atau pengaturan diatur ulang.',
                    ],
                    'callout' => 'Jangan pernah menggunakan kredensial pribadi atau admin produksi. Selalu gunakan akun uji staging yang terpisah.',
                ],
                [
                    'heading' => 'Isolasi kredensial & penyensoran',
                    'paragraphs' => [
                        'Saat akun uji digunakan, TRACE menyensor kredensial dari Arahan pengujian, menyembunyikan nilai formulir pada tangkapan layar setelah masuk, dan mengecualikan isi permintaan serta token rahasia dari jejak diagnostik.',
                    ],
                ],
            ],
        ],
        'understanding-runs' => [
            'title' => 'Membaca hasil pengujian',
            'summary' => 'Memahami status pengujian, bagian yang dapat diperkecil, Diagnosis model, Hasil verifikasi, temuan, dan linimasa.',
            'sections' => [
                [
                    'heading' => 'Navigasi halaman pengujian yang panjang',
                    'paragraphs' => [
                        'Setiap bagian pada halaman Pengujian dapat dibuka atau ditutup dengan mengeklik baris judulnya. Gunakan tombol Tutup semua bagian / Buka semua bagian pada baris metadata pengujian untuk melipat atau membuka seluruh bagian sekaligus.',
                        'Status lipatan diingat per pengujian selama sesi berjalan. Pencarian browser (Ctrl+F / Cmd+F) dan tautan #finding akan otomatis membuka bagian terlipat yang memuat hasil pencarian.',
                    ],
                ],
                [
                    'heading' => 'Penjelasan setiap bagian',
                    'items' => [
                        ['term' => 'Hasil aturan & Aturan referensi', 'detail' => 'Tertutup secara bawaan di bagian atas. Menampilkan jumlah lulus/gagal/dilewati untuk aturan yang dijalankan serta daftar aturan panduan yang dirujuk.'],
                        ['term' => 'Ringkasan laporan', 'detail' => 'Ringkasan Markdown mengenai halaman yang diperiksa, sektor yang diaudit, dan temuan utama.'],
                        ['term' => 'Ringkasan perbaikan & Diagnosis model', 'detail' => 'Menjelaskan akar masalah serta perubahan kode/dependensi yang disiapkan model, lengkap dengan tautan ke temuan dan halaman Perubahan.'],
                        ['term' => 'Hasil verifikasi', 'detail' => 'Menampilkan hasil akhir pemeriksaan sandbox terhadap patch final (tes, linter, build, cek HTTP). Pemeriksaan awal sebelum perbaikan disembunyikan dalam lipatan terpisah agar status akhir tetap jelas.'],
                        ['term' => 'Aktivitas model', 'detail' => 'Menampilkan langkah penalaran dan pemanggilan alat secara kronologis beserta tombol Buka/Tutup semua blok penalaran.'],
                        ['term' => 'Cakupan sektor & Temuan', 'detail' => 'Merinci cakupan tiap sektor QA (UI, Keamanan, Backend, Basis Data, Performa, dll.) lengkap dengan filter sektor, tingkat keparahan, serta penanda CISA KEV untuk CVE yang dieksploitasi.'],
                        ['term' => 'Aktivitas browser & Linimasa pengujian', 'detail' => 'Menampilkan tangkapan layar terbaru dan daftar langkah pengujian beserta tangkapan layar per langkah.'],
                    ],
                ],
            ],
        ],
        'changes-and-prs' => [
            'title' => 'Perubahan & pull request',
            'summary' => 'Meninjau diff kode, memilih berkas, memahami pengikatan commit penerapan, serta memublikasikan atau menggabungkan PR.',
            'sections' => [
                [
                    'heading' => 'Meninjau & memilih perubahan',
                    'paragraphs' => [
                        'Buka tab Perubahan (atau klik Tinjau perubahan dari hasil pengujian) untuk memeriksa diff setiap berkas. Jika tersedia beberapa kandidat perbaikan, gunakan pemilih versi kandidat untuk membandingkannya.',
                        'Anda dapat mencentang atau menghapus centang berkas tertentu agar hanya berkas yang disetujui yang dimasukkan ke branch perbaikan.',
                    ],
                ],
                [
                    'heading' => 'Mode publikasi',
                    'items' => [
                        ['term' => 'Draf pull request', 'detail' => 'Membuat draf PR di GitHub agar tim dapat meninjau CI dan kode sebelum menandainya siap ditinjau.'],
                        ['term' => 'Pull request terbuka', 'detail' => 'Membuat PR terbuka yang langsung siap ditinjau dan digabungkan.'],
                        ['term' => 'Penggabungan otomatis / Gabungkan ke repo', 'detail' => 'Meminta auto-merge GitHub (atau menggabungkan setelah aturan repositori terpenuhi). Aturan proteksi branch di GitHub tetap berlaku penuh.'],
                        ['term' => 'Hanya usulan (kebijakan proyek)', 'detail' => 'Menyimpan diff terverifikasi di TRACE tanpa mendorong branch atau membuka PR otomatis.'],
                    ],
                ],
                [
                    'heading' => 'Pengikatan commit penerapan (SHA)',
                    'paragraphs' => [
                        'Untuk publikasi PR terverifikasi, TRACE memastikan commit repositori sesuai dengan revisi aplikasi yang diterapkan. Isi SHA commit penerapan di pengaturan proyek atau kirimkan header HTTP X-AutoQA-Commit dari server staging.',
                        'Jika SHA penerapan belum dicatat, TRACE menggunakan commit terbaru pada branch utama untuk peninjauan dan menandainya sebagai revisi belum terverifikasi.',
                    ],
                ],
            ],
        ],
        'github-integration' => [
            'title' => 'GitHub App & izin akses',
            'summary' => 'Menghubungkan akun GitHub, memasang TRACE GitHub App, dan mengatur izin baca atau tulis repositori.',
            'sections' => [
                [
                    'heading' => 'Langkah penyiapan',
                    'steps' => [
                        ['title' => '1. Pasang TRACE GitHub App', 'body' => 'Buka Pengaturan → Koneksi GitHub lalu pasang aplikasi pada akun pribadi atau organisasi pemilik repositori target.'],
                        ['title' => '2. Hubungkan akun GitHub Anda', 'body' => 'Masuk dengan GitHub di Pengaturan agar TRACE dapat memverifikasi izin repositori dan hanya mengakses repositori yang Anda miliki izinnya.'],
                        ['title' => '3. Tautkan repositori ke proyek', 'body' => 'Masukkan URL repositori (https://github.com/owner/repo) dan branch utama di Pengaturan proyek, lalu klik Periksa koneksi.'],
                    ],
                ],
                [
                    'heading' => 'Izin yang diperlukan',
                    'items' => [
                        ['term' => 'QA baca-saja & audit kode', 'detail' => 'Memerlukan Contents (Read-only) dan Metadata (Read-only) untuk peninjauan kode, audit dependensi, dan usulan diff tanpa mendorong branch.'],
                        ['term' => 'Publikasi & penggabungan PR', 'detail' => 'Memerlukan Contents (Read & write) dan Pull requests (Read & write), serta izin tulis pada akun GitHub yang terhubung.'],
                    ],
                    'callout' => 'Butuh panduan langkah demi langkah dengan tangkapan layar? Buka panduan visual GitHub App melalui tombol di bawah.',
                ],
            ],
        ],
        'models-and-settings' => [
            'title' => 'Model AI, tema & pengaturan',
            'summary' => 'Mengatur penyedia model AI, bahasa antarmuka, tema terang/gelap, dan warna aksen ruang kerja.',
            'sections' => [
                [
                    'heading' => 'Konfigurasi model AI',
                    'paragraphs' => [
                        'Atur penyedia model pilihan Anda di Pengaturan → Pengaturan model. Model yang terhubung diperlukan untuk peninjauan browser terpandu, pembuatan prompt otomatis, serta mode Uji dan perbaiki.',
                        'Jika model belum diatur atau sedang tidak tersedia, Anda tetap dapat menjalankan mode Hanya pemeriksaan untuk audit browser dan dependensi berbasis aturan.',
                    ],
                ],
                [
                    'heading' => 'Tampilan & bahasa',
                    'items' => [
                        ['term' => 'Bahasa', 'detail' => 'Pilih English atau Bahasa Indonesia di Pengaturan. Seluruh navigasi, hasil pengujian, label verifikasi, dan dokumentasi bantuan mengikuti bahasa pilihan Anda.'],
                        ['term' => 'Tema', 'detail' => 'Pilih mode Terang atau Gelap sesuai kenyamanan pencahayaan kerja Anda.'],
                        ['term' => 'Warna aksen', 'detail' => 'Pilih Pine Teal (bawaan), Slate Blue, Terracotta, Indigo, atau Graphite. Warna status lulus/peringatan/gagal tetap konsisten agar mudah dikenali.'],
                    ],
                ],
            ],
        ],
        'troubleshooting' => [
            'title' => 'Pemecahan masalah',
            'summary' => 'Solusi cepat untuk kendala koneksi, revisi belum terverifikasi, kegagalan sandbox, dan sinkronisasi status PR.',
            'sections' => [
                [
                    'heading' => 'Masalah umum & solusinya',
                    'items' => [
                        ['term' => 'Pemeriksaan koneksi gagal atau Akses ditolak', 'detail' => 'Pastikan TRACE GitHub App sudah terpasang pada repositori target di pengaturan GitHub, lalu hubungkan ulang akun GitHub Anda di Pengaturan → Koneksi GitHub.'],
                        ['term' => 'Publikasi terblokir: revisi belum terverifikasi', 'detail' => 'Isi SHA commit penerapan pada Pengaturan proyek atau kirimkan header X-AutoQA-Commit dari lingkungan staging agar TRACE dapat memastikan kecocokan revisi.'],
                        ['term' => 'Model tidak tersedia / terkena batas kuota', 'detail' => 'Periksa kunci API atau alamat model di Pengaturan → Pengaturan model, atau klik Beralih ke Hanya pemeriksaan pada banner Pengujian.'],
                        ['term' => 'Banner draf PR masih muncul setelah digabung di GitHub', 'detail' => 'TRACE otomatis menyinkronkan status PR tergabung/tertutup saat Anda membuka tab Pull request atau menyegarkan halaman Pengujian (cache hingga 60 detik).'],
                        ['term' => 'Verifikasi sandbox belum lulus', 'detail' => 'Buka bagian Hasil verifikasi pada pengujian untuk melihat perintah yang gagal, lalu tinjau diff di tab Perubahan sebelum menyesuaikan atau mengulang pengujian.'],
                    ],
                ],
            ],
        ],
    ],
];
