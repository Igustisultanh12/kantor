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

    // Cloudflare Turnstile (login & aktivasi aplikasi mobile).
    // Site key bersifat publik; secret key WAJIB hanya di .env server.
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY', '0x4AAAAAAFV6406Da-2XrWTF'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
    ],

    'agora' => [
        // App ID bersifat publik (dipakai klien); sertifikat TIDAK punya nilai bawaan.
        'app_id' => env('AGORA_APP_ID', '19daeb63b0ec46f2b02197c9fbbe81d6'),
        'app_certificate' => env('AGORA_APP_CERTIFICATE'),
    ],

    // Geofence presensi (audit S06). Kosong = pemeriksaan jarak tidak aktif.
    'attendance' => [
        'office_lat' => env('ATTENDANCE_OFFICE_LAT'),
        'office_lng' => env('ATTENDANCE_OFFICE_LNG'),
        'radius_m' => env('ATTENDANCE_RADIUS_M', 500),
        'max_accuracy_m' => env('ATTENDANCE_MAX_ACCURACY_M', 150),
    ],

    // Host webhook API Integrasi yang boleh berada di jaringan lokal, dipisah koma. Kosong = LAN ditolak.
    'api_webhook' => [
        'lan_hosts' => array_values(array_filter(array_map(fn ($h) => strtolower(trim($h)), explode(',', (string) env('API_WEBHOOK_LAN_HOSTS', ''))))),
    ],

    // ADMINTEL: aplikasi pemohon di luar SINDEN. Cadangan saja: alamat dari menu Integrasi API didahulukan (App\Support\Admintel).
    'admintel' => [
        'url' => rtrim((string) env('ADMINTEL_URL', ''), '/'),
        // Kunci HMAC nomor identitas. Kosong = diturunkan dari APP_KEY. Bila diganti: pemohon:isi-identitas --simpan.
        'identitas_key' => env('IDENTITAS_HASH_KEY'),
    ],

    // Token integrasi portal PESS (wajib diisi di .env produksi; tanpa nilai bawaan).
    'pess' => [
        'token' => env('PESS_API_TOKEN'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],

];
