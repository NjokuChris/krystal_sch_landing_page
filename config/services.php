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
        'token' => env('POSTMARK_TOKEN'),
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

    'paystack' => [
        'public_key' => env('PAYSTACK_PUBLIC_KEY'),
        'secret_key' => env('PAYSTACK_SECRET_KEY'),
        'base_url'   => env('PAYSTACK_PAYMENT_URL', 'https://api.paystack.co'),
    ],

    'flutterwave' => [
        'public_key'  => env('FLW_PUBLIC_KEY'),
        'secret_key'  => env('FLW_SECRET_KEY'),
        'secret_hash' => env('FLW_SECRET_HASH'),
        'base_url'    => env('FLW_PAYMENT_URL', 'https://api.flutterwave.com/v3'),
    ],

    'bank_transfer' => [
        'bank_name'      => env('KRYSTAL_BANK_NAME', 'Zenith Bank Plc'),
        'account_name'   => env('KRYSTAL_ACCOUNT_NAME', 'Krystal Education Technologies Ltd'),
        'account_number' => env('KRYSTAL_ACCOUNT_NUMBER', '1012345678'),
    ],

];
