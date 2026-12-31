<?php

// Keys for sensitive values (Aadhaar, bank account). Required outside local and testing.
// To rotate: give the new key a new CREDIN_DATA_KEY_ID and list the old one in CREDIN_PREVIOUS_DATA_KEYS as "id:key".
// CREDIN_HASH_KEY cannot be rotated: duplicate checks match on it.
return [
    'data_key' => env('CREDIN_DATA_KEY'),
    'data_key_id' => env('CREDIN_DATA_KEY_ID', 'k1'),
    'previous_data_keys' => env('CREDIN_PREVIOUS_DATA_KEYS'),
    'hash_key' => env('CREDIN_HASH_KEY'),
];
