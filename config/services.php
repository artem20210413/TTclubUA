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
    'autoria' => [
        'api_key' => env('AUTORIA_API_KEY'),
    ],
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        // Free-form texts (monthly mention stats).
        'model' => env('GEMINI_MODEL', 'gemini-helium'),
        // Daily digest models; thinking = Gemini thinkingLevel (minimal|low|medium|high, empty = model default).
        'digest' => [
            'primary' => [
                'model' => env('GEMINI_DIGEST_MODEL', 'gemini-helium'),
                'thinking' => env('GEMINI_DIGEST_THINKING', 'low'),
            ],
            'fallback' => [
                'model' => env('GEMINI_DIGEST_FALLBACK_MODEL', 'gemini-3.5-flash-lite'),
                'thinking' => env('GEMINI_DIGEST_FALLBACK_THINKING', 'high'),
            ],
        ],
    ],
    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],
    'monobank' => [
        'token' => env('MONOBANK_TOKEN'),
        'jarId' => env('MONOBANK_JAR_ID'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'telegram' => [
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
    ],
];
