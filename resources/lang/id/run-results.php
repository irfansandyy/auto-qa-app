<?php

return [
    'repair' => 'Ringkasan perbaikan',
    'changed_files' => ':count berkas diubah',
    'patch_state' => [
        'proposed' => 'Usulan',
        'verified' => 'Terverifikasi',
        'published' => 'Pull request dibuat',
    ],
    'review_changes' => 'Tinjau perubahan',
    'view_run' => 'Buka ringkasan pengujian',
    'create_draft' => 'Buat draf pull request',
    'create_auto_merge' => 'Buat pull request dan aktifkan penggabungan otomatis',
    'confirm_draft' => 'Buat draf pull request untuk perbaikan terverifikasi ini?',
    'confirm_auto_merge' => 'Buat pull request dan minta GitHub menggabungkannya setelah persyaratan repositori terpenuhi?',
    'publication' => [
        'opened' => 'Pull request telah dibuka',
        'auto_merge_enabled' => 'Penggabungan otomatis diminta ke GitHub',
        'auto_merge_hint' => 'GitHub menggabungkan perubahan setelah persyaratan repositori terpenuhi.',
    ],
    'review_pr' => 'Tinjau pull request',
    'verification' => [
        'passed' => 'Semua pemeriksaan verifikasi lulus.',
        'incomplete' => 'Verifikasi belum memastikan perbaikan siap dipublikasikan.',
    ],
    'gates' => [
        'baseline_suite' => 'Tes yang sudah ada pada kode awal',
        'baseline_regression_assertion' => 'Masalah terulang pada kode awal',
        'patched_regression' => 'Tes regresi setelah perbaikan',
        'patched_suite' => 'Tes yang sudah ada setelah perbaikan',
        'original_replay' => 'Alur browser awal setelah perbaikan',
        'control_replay' => 'Alur browser pembanding setelah perbaikan',
    ],
    'gate_status' => [
        'passed' => 'Lulus',
        'failed' => 'Tidak lulus',
        'not_recorded' => 'Belum ada hasil',
    ],
    'tests' => ':count tes',
    'revisited_pages' => 'Mengunjungi kembali :count halaman dengan masalah yang pernah tercatat.',
    'kev' => [
        'title' => 'Katalog CISA',
        'status' => [
            'reviewed' => 'Diperiksa',
            'unavailable' => 'Tidak tersedia',
            'not_needed' => 'Tidak ada ID CVE untuk diperiksa',
            'not_checked' => 'Belum ada hasil',
            'disabled' => 'Dinonaktifkan',
        ],
        'matches' => ':count CVE tercantum di katalog kerentanan yang diketahui telah dieksploitasi.',
    ],
    'finding' => [
        'installed' => 'Versi terpasang',
        'fixed_versions' => 'Versi dengan perbaikan',
        'cves' => 'ID CVE',
        'kev_cves' => 'Terdaftar di CISA',
        'viewport' => 'Tampilan',
        'viewport_label' => ['desktop' => 'Desktop', 'mobile' => 'Ponsel'],
    ],
];
