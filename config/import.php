<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Background import feature flag
    |--------------------------------------------------------------------------
    |
    | Master switch for the reliable background import system. When disabled,
    | the API endpoints return 404 and no jobs are dispatched. Kept as a flag
    | so the whole feature can be removed/rolled back without code changes.
    |
    */
    'enabled' => env('IMPORT_BACKGROUND_ENABLED', true),

    /*
    | Number of contact rows processed per batch job. See ADR in README.
    */
    'batch_size' => env('IMPORT_BATCH_SIZE', 50),

    /*
    | Disk used to store uploaded import files until processing completes.
    */
    'disk' => env('IMPORT_DISK', 'local'),

    /*
    | Detect duplicate uploads (same account + file hash) within this window
    | (minutes). 0 disables duplicate detection.
    */
    'duplicate_window_minutes' => env('IMPORT_DUPLICATE_WINDOW', 60),

    /*
    | An import still in `processing` after this many minutes is considered
    | stuck and is eligible for recovery. See RecoverStuckImports command.
    */
    'stuck_after_minutes' => env('IMPORT_STUCK_AFTER_MINUTES', 30),

    /*
    | How many of the most recent per-row errors to embed inline in the fast
    | progress endpoint. Full list lives in import_job_errors / errors.csv.
    */
    'inline_errors_limit' => env('IMPORT_INLINE_ERRORS_LIMIT', 10),

    /*
    | Queue name the import jobs are pushed onto.
    */
    'queue' => env('IMPORT_QUEUE', 'imports'),
];
