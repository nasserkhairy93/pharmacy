<?php

return [
    // where the pharmacy's own copies of its data live, and how many are kept
    'backup_dir' => env('PHARMACY_BACKUP_DIR', storage_path('app/backups')),
    'backup_keep' => (int) env('PHARMACY_BACKUP_KEEP', 14),
    // photos of prescriptions, kept on this machine only
    'rx_dir' => env('PHARMACY_RX_DIR', storage_path('app/prescriptions')),
];
