<?php

return [
    'storage' => [
        'disk' => env('BACKUP_IMPORT_DISK', 'backup_private'),
        'prefix' => env('BACKUP_IMPORT_PREFIX','backups'),
    ],
    'console' => [
        'enabled' => false,
    ],
    'export' => [],
    'import' => [
        'profiles' => [],
    ],
    'datasets' => [],
    'archive' => [
        'encryption_key' => env('BACKUP_IMPORT_ENCRYPTION_KEY'),
    ],
];
