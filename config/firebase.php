<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Firebase Environment (development | production)
    |--------------------------------------------------------------------------
    */
    'environment' => env('FIREBASE_ENV', env('APP_ENV', 'production')),

    /*
    |--------------------------------------------------------------------------
    | Optional Feature Flags (System Works 100% Offline When False)
    |--------------------------------------------------------------------------
    */
    'auth_enabled' => (bool) env('FIREBASE_AUTH_ENABLED', false),
    'firestore_enabled' => (bool) env('FIREBASE_FIRESTORE_ENABLED', false),
    'storage_enabled' => (bool) env('FIREBASE_STORAGE_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Firebase Project & Endpoints (Env-Only, Never Commit Secrets)
    |--------------------------------------------------------------------------
    */
    'project_id' => env('FIREBASE_PROJECT_ID'),
    'api_key' => env('FIREBASE_API_KEY'),
    'auth_domain' => env('FIREBASE_AUTH_DOMAIN'),
    'database_url' => env('FIREBASE_DATABASE_URL'),
    'storage_bucket' => env('FIREBASE_STORAGE_BUCKET'),
    'messaging_sender_id' => env('FIREBASE_MESSAGING_SENDER_ID'),
    'app_id' => env('FIREBASE_APP_ID'),

    /*
    |--------------------------------------------------------------------------
    | Server-Only Service Account JSON Path (Never Expose to Electron/Renderer)
    |--------------------------------------------------------------------------
    */
    'credentials_path' => env('FIREBASE_CREDENTIALS', storage_path('app/private/firebase-service-account.json')),

    /*
    |--------------------------------------------------------------------------
    | Pharmacy & Branch Tenant Identifiers
    |--------------------------------------------------------------------------
    */
    'pharmacy_id' => env('PHARMACY_UUID', 'default-pharmacy'),
    'branch_id' => env('BRANCH_UUID', 'main-branch'),

    /*
    |--------------------------------------------------------------------------
    | Network & Backup Configuration
    |--------------------------------------------------------------------------
    */
    'timeout' => (int) env('FIREBASE_HTTP_TIMEOUT', 5),
    'backup_encryption_key' => env('FIREBASE_BACKUP_KEY', env('APP_KEY')),
];

