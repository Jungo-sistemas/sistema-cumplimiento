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

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-4-8'),
        'change_model' => env('ANTHROPIC_CHANGE_MODEL', 'claude-haiku-4-5-20251001'),
    ],

    // API de Tarjeta Clara (una key por razón social, ver ClaraAccount).
    'clara' => [
        'base_url' => env('CLARA_BASE_URL', 'https://public-api.mx.clara.com'),
        // Carpeta con una subcarpeta por empresa (api2026_credentials.json, public_key.crt,
        // private_key.key). Solo la usa ClaraAccountSeeder para cargar las credenciales; va fuera
        // del proyecto y nunca en git.
        'credentials_path' => env('CLARA_CREDENTIALS_PATH'),
        // "Una actualización al día por empresa" se cuenta en este huso horario.
        'timezone' => env('CLARA_TIMEZONE', 'America/Mexico_City'),
        // Primera actualización de una cuenta sin datos previos (ni Excel): desde esta fecha de
        // última actualización. Vacío = los últimos 7 días.
        'sync_from' => env('CLARA_SYNC_FROM'),
        // Tope de páginas (100 transacciones c/u) en una actualización, para no gastar llamadas de más.
        'max_pages' => (int) env('CLARA_MAX_PAGES', 30),
        // Folios fiscales (ClaraInvoiceFetcher): de la lista de facturas, 100 por llamada. Máximo de
        // llamadas de folios por actualización (lo que falte sigue en la siguiente) y hasta cuántos
        // días atrás se buscan solos; lo más viejo se busca con el botón manual del tablero.
        'invoice_pages' => (int) env('CLARA_INVOICE_PAGES', 12),
        'invoice_window_days' => (int) env('CLARA_INVOICE_WINDOW_DAYS', 120),
        // Avisos del tablero: llamadas del plan al mes, las que se apartan para pruebas hechas
        // fuera del sistema (no quedan en clara_sync_runs) y desde qué % de uso se avisa.
        // Límite por empresa si la cuenta no tiene uno propio (clara_accounts.monthly_call_limit).
        'monthly_call_limit' => (int) env('CLARA_MONTHLY_CALL_LIMIT', 400),
        'reserved_calls' => (int) env('CLARA_RESERVED_CALLS', 15),
        'calls_warning_pct' => (int) env('CLARA_CALLS_WARNING_PCT', 80),
        'timeout' => (int) env('CLARA_TIMEOUT', 30),
    ],

];
