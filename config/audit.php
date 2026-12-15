<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Audit database connection
    |--------------------------------------------------------------------------
    |
    | Null means the default connection. The audit row is written inside the
    | caller's transaction when they share a connection, so an audit entry
    | only survives if the business change it describes was committed.
    |
    */

    'connection' => env('AUDIT_DB_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Genesis hash
    |--------------------------------------------------------------------------
    |
    | prev_hash of the very first row in the chain.
    |
    */

    'genesis_hash' => str_repeat('0', 64),

    /*
    |--------------------------------------------------------------------------
    | Identifier hashing key
    |--------------------------------------------------------------------------
    |
    | Salt (HMAC key) used to hash identifiers that must never be stored in
    | plain text, such as the email typed into a failed login. Falls back to
    | APP_KEY. Changing it breaks correlation with older entries.
    |
    */

    'identifier_hash_key' => env('AUDIT_IDENTIFIER_HASH_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Daily export directory
    |--------------------------------------------------------------------------
    |
    | Where `audit:export` writes gzipped JSONL files for off-site copies.
    |
    */

    'export_path' => storage_path('app/audit-exports'),

];
