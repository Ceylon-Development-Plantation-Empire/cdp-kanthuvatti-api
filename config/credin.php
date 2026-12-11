<?php

return [
    /*
    | Keys for sensitive values (Aadhaar, bank account, ID numbers). Required outside local and testing.
    |
    | To rotate the encryption key: give the new key a new CREDIN_DATA_KEY_ID, and list the old one
    | in CREDIN_PREVIOUS_DATA_KEYS as "id:key,id:key". Values written before key ids existed are
    | tried against every listed key.
    |
    | CREDIN_HASH_KEY cannot be rotated: duplicate checks match on it.
    | Outside production a key derived from APP_KEY is used when unset.
    */
    'data_key' => env('CREDIN_DATA_KEY'),
    'data_key_id' => env('CREDIN_DATA_KEY_ID', 'k1'),
    'previous_data_keys' => env('CREDIN_PREVIOUS_DATA_KEYS'),
    'hash_key' => env('CREDIN_HASH_KEY'),

    /*
    | Backups. The password protects the archive and must be kept somewhere other than the backup
    | itself. Retention and run times are settings, not configuration.
    */
    'backup' => [
        'disk' => env('CREDIN_BACKUP_DISK', 'backup'),
        'password' => env('CREDIN_BACKUP_PASSWORD'),
        'mysqldump' => env('MYSQL_DUMP_PATH', 'mysqldump'),
        'mysql' => env('MYSQL_CLIENT_PATH', 'mysql'),
        'scratch_database' => env('CREDIN_BACKUP_SCRATCH_DATABASE'),
    ],
];
