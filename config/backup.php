<?php

// Nightly database backup (php artisan backup:database). See .env.example.
return [

    // Full path to mysqldump; cPanel usually has /usr/bin/mysqldump. Empty = look it up on PATH.
    'mysqldump_path' => env('BACKUP_MYSQLDUMP_PATH') ?: 'mysqldump',

    // Days of dated dumps kept in storage/app/backups (today included).
    'keep_days' => (int) env('BACKUP_KEEP_DAYS', 14),

    // Names the file by this calendar day and schedules the 02:00 run in it.
    'timezone' => env('BACKUP_TIMEZONE', 'Asia/Kolkata'),

    // Sent a short email when a backup fails (best-effort, via the default mailer).
    'notify_email' => env('BACKUP_NOTIFY_EMAIL'),

    // AES-256-GCM encryption of the dump. The key is deliberately separate
    // from APP_KEY: a backup must stay restorable even if APP_KEY is lost.
    'encrypt' => (bool) env('BACKUP_ENCRYPT', false),
    'encryption_key' => env('BACKUP_ENCRYPTION_KEY'),

];
