<?php

return [
    'app_id' => env('GITHUB_APP_ID'),
    'app_slug' => env('GITHUB_APP_SLUG'),
    'client_id' => env('GITHUB_APP_CLIENT_ID'),
    'client_secret' => env('GITHUB_APP_CLIENT_SECRET'),
    'private_key_path' => env('GITHUB_APP_PRIVATE_KEY_PATH'),
    // Optional: pin the expected installation. Otherwise discover it from the repository.
    'installation_id' => env('GITHUB_APP_INSTALLATION_ID'),
    'api_version' => env('GITHUB_API_VERSION', '2026-03-10'),
    'max_read_file_bytes' => 512 * 1024,
    'max_read_total_bytes' => 4 * 1024 * 1024,
    'max_archive_bytes' => 50 * 1024 * 1024,
];
