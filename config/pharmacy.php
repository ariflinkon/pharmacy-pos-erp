<?php

return [
    // The website where owners have their account and buy a package. It is never named inside the app.
    'site_url' => rtrim((string) env('SITE_URL', 'https://geckox.net'), '/'),
    'tool_code' => 'geckox-pharmacy',
    'tool_secret' => env('TOOL_SECRET'),
    // Encrypts health data, phone numbers and prescriptions. Not the APP_KEY, and never in the database or in a backup.
    'patient_key' => env('PATIENT_KEY'),
    'backup_key' => env('BACKUP_KEY'),
    // A shop that anybody may try without signing in. Set back every night.
    'demo_open' => (bool) env('DEMO_OPEN', false),
    'product_page' => env('PRODUCT_PAGE', '/pharmacy-software'),
    'reader' => env('READER_URL'),                                   // F042, F073: empty = not set up
    'reader_key' => env('READER_KEY'),
    'backup_dir' => env('BACKUP_DIR'),                                  // a folder outside the web root; empty = storage/app/backups
];
