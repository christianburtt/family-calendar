<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | Where receipt images and PDFs are kept. Null means the environment's
    | default disk, which is what Laravel Cloud expects when attaching a
    | private bucket. A self-hosted install can name a disk instead.
    |
    */

    'disk' => env('SHOPPING_DISK') ?: null,

    /*
    |--------------------------------------------------------------------------
    | Uploads
    |--------------------------------------------------------------------------
    |
    | Long supermarket receipts often need several photos stitched together in
    | page order. Keep upload sizes and accepted MIME types explicit here and
    | in the request validation rules.
    |
    */

    'max_upload_mb' => (int) env('SHOPPING_MAX_UPLOAD_MB', 25),

    'max_files_per_receipt' => 5,

    'accepted_mime_types' => [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/heic',
        'image/heif',
        'image/webp',
    ],

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | Default currency pre-filled for new receipts and used when grouping spend
    | summaries.
    |
    */

    'default_currency' => env('SHOPPING_DEFAULT_CURRENCY', 'RON'),

    /*
    |--------------------------------------------------------------------------
    | OCR
    |--------------------------------------------------------------------------
    |
    | Driver-based receipt OCR so local development and Pest tests work with
    | zero API keys ("null") while production inherits Opper credentials.
    |
    */

    'ocr' => [
        'driver' => env('SHOPPING_OCR_DRIVER', 'null'),

        'base_url' => env('SHOPPING_OCR_BASE_URL', env('MEDICAL_OCR_BASE_URL', 'https://api.opper.ai')),

        'api_key' => env('SHOPPING_OCR_API_KEY', env('OPPER_API_KEY')),

        'model' => env('SHOPPING_OCR_MODEL', env('MEDICAL_OCR_MODEL', 'mistral/mistral-ocr-latest')),

        'timeout' => (int) env('SHOPPING_OCR_TIMEOUT', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Structured Receipt Extraction
    |--------------------------------------------------------------------------
    |
    | Extracts store name, purchase date, currency, total, and line items from
    | the OCR markdown into a structured schema.
    |
    */

    'extractor' => [
        'driver' => env('SHOPPING_EXTRACTOR_DRIVER', 'null'),

        'base_url' => env('SHOPPING_EXTRACTOR_BASE_URL', env('MEDICAL_OCR_BASE_URL', 'https://api.opper.ai')),

        'api_key' => env('SHOPPING_EXTRACTOR_API_KEY', env('OPPER_API_KEY')),

        'model' => env('SHOPPING_EXTRACTOR_MODEL', env('MEDICAL_METADATA_MODEL', 'deepseek-v4.1-flash')),

        'timeout' => (int) env('SHOPPING_EXTRACTOR_TIMEOUT', 60),
    ],

];
