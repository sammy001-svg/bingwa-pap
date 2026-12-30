<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    // Safaricom Daraja, for agents buying tokens with an M-Pesa prompt.
    'mpesa' => [
        'live' => env('MPESA_ENV', 'live') === 'live',
        'type' => env('MPESA_TYPE', 'paybill'),
        // For a Till this is the store or head office number, and 'till' is the number customers see.
        'shortcode' => env('MPESA_SHORTCODE'),
        'till' => env('MPESA_TILL'),
        'key' => env('MPESA_CONSUMER_KEY'),
        'secret' => env('MPESA_CONSUMER_SECRET'),
        'passkey' => env('MPESA_PASSKEY'),
        // Where Safaricom's messages come from. A payment from anywhere else waits for the agent to check it.
        'ips' => array_filter(array_map('trim', explode(',', (string) env('MPESA_IPS', '196.201.212.0/22')))),
        // Only for testing from a computer that is not on the internet. Empty means APP_URL.
        'callback_base' => env('MPESA_CALLBACK_BASE'),
    ],

    // Our own Onfon Media account. A shop can connect another one for its receipts; that one is in the database.
    'onfon' => [
        'client_id' => env('ONFON_SMS_CLIENT_ID'),
        'key' => env('ONFON_SMS_API_KEY'),
        // Empty when Onfon gave none. Then the API key is used in its place.
        'access_key' => env('ONFON_SMS_ACCESS_KEY'),
        'sender' => env('ONFON_SMS_SENDER'),
        // Codes may use this many a day, and all other texts the same again.
        'daily_limit' => (int) env('ONFON_SMS_DAILY_LIMIT', 1000),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
