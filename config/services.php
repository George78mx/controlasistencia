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

    // API externa de incidencias (permisos, vacaciones, etc.). Los valores viven en .env.
    'incidencias_api' => [
        'url' => env('INCIDENCIAS_API_URL'),
        'token' => env('INCIDENCIAS_API_TOKEN'),
        'timeout' => (int) env('INCIDENCIAS_API_TIMEOUT', 20),
        'por_pagina' => (int) env('INCIDENCIAS_API_POR_PAGINA', 50),
        // Solo se registran las incidencias con estos estados (separados por coma)
        'estados' => array_filter(array_map('trim', explode(',', env('INCIDENCIAS_API_ESTADOS', 'approved,aprobado,aprobada')))),
        'activa' => (bool) env('INCIDENCIAS_API_ACTIVA', false),
        'hora' => env('INCIDENCIAS_API_HORA', '23:30'),
        // Además de hoy, revisa estos días hacia atrás por si una incidencia se aprobó tarde
        'dias_revision' => (int) env('INCIDENCIAS_API_DIAS_REVISION', 3),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
