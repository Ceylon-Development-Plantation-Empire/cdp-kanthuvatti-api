<?php

return [
    /*
    | Keys for sensitive values (Aadhaar and other ID numbers). Set both in production.
    | Changing either after data exists makes stored values unreadable or unmatchable.
    | Outside production a key derived from APP_KEY is used when unset.
    */
    'data_key' => env('CREDIN_DATA_KEY'),
    'hash_key' => env('CREDIN_HASH_KEY'),
];
