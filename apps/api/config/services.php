<?php

return [

    // SaaS de RRHH propio (Personal → Sincronización). "fake" usa el simulador del contrato
    // (solo fuera de producción) mientras el SaaS de RRHH no exista.
    'hr_saas' => [
        'driver' => env('HR_SAAS_DRIVER', 'http'),
    ],

    // SaaS contable (D-43): http = entrega real; fake = simulador, solo fuera de producción.
    'accounting_saas' => [
        'driver' => env('ACCOUNTING_SAAS_DRIVER', 'http'),
    ],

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

    // Avisos al celular del portal (Web Push). Sin claves, el portal no ofrece activarlos.
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT', 'mailto:soporte@intelectaerp.com'),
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

];
