<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'provider' => [
        'master_key' => env('PROVIDER_MASTER_KEY'),
    ],

    'receipt_ocr' => [
        'enabled' => (bool) env('RECEIPT_OCR_ENABLED', true),
        'tessdata_dir' => env('RECEIPT_OCR_TESSDATA_DIR'),
        // Supported templates are separate from the banks allowed for payment.
        'bank_aliases' => [
            'بنك الخرطوم - بنكك' => 'bankak', 'بنك الخرطوم' => 'bankak', 'بنكك' => 'bankak',
            'bankak' => 'bankak', 'bank of khartoum' => 'bankak',
        ],
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-flash-lite-latest'),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'ca_bundle' => env('AI_CA_BUNDLE'),
        'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 2048),
        'max_input_chars' => (int) env('AI_MAX_INPUT_CHARS', 12000),
        'timeout_seconds' => (int) env('AI_TIMEOUT_SECONDS', 25),
    ],

    'ai' => [
        'priority' => env('AI_PROVIDER_PRIORITY', 'gemini,gemma,groq,openrouter'),
        'gemma_model' => env('AI_GEMMA_MODEL', 'gemma-3-27b-it'),
        'groq' => [
            'api_key' => env('GROQ_API_KEY'),
            'model' => env('GROQ_MODEL', 'qwen/qwen3.8-27b'),
            'base_url' => env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'),
        ],
        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'model' => env('OPENROUTER_MODEL', 'openrouter/free'),
            'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
        ],
        'cloudflare' => [
            'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
            'api_token' => env('CLOUDFLARE_API_TOKEN'),
            'image_model' => env('CLOUDFLARE_IMAGE_MODEL', '@cf/black-forest-labs/flux-1-schnell'),
        ],
    ],

];
