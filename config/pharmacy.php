<?php

return [
    // where the pharmacy's own copies of its data live, and how many are kept
    'backup_dir' => env('PHARMACY_BACKUP_DIR', storage_path('app/backups')),
    'backup_keep' => (int) env('PHARMACY_BACKUP_KEEP', 14),
];
