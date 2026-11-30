<?php
/**
 * Copy this file to app/config.php and fill in your own values.
 * app/config.php holds secrets: never commit it or share it.
 */
return [
    'base_url'             => 'https://tickets.yourwebsite.com', // no trailing slash
    'main_site_url'        => 'https://yourwebsite.com',         // "Back to website" link
    'organiser_name'       => 'Your Brand Name',
    'timezone'             => 'Asia/Kolkata',
    'default_country_code' => '91',

    'db' => [
        // 'mysql' on Hostinger. 'sqlite' is for local development only.
        'driver'   => 'mysql',
        'host'     => 'localhost',
        'port'     => 3306,
        'name'     => 'u123_tickets',
        'user'     => 'u123_tickets',
        'password' => '',
        'sqlite_path' => __DIR__ . '/data/dev.sqlite',
    ],

    // Prefer putting these in the .env file (see .env.example): RAZORPAY_KEY_ID,
    // RAZORPAY_KEY_SECRET and RAZORPAY_WEBHOOK_SECRET there override the values below.
    'razorpay' => [
        'key_id'         => 'rzp_test_XXXXXXXX', // rzp_live_... after KYC
        'key_secret'     => '',
        'webhook_secret' => '',                  // different in test and live mode
    ],

    // Mail and WhatsApp settings can also go in .env (see .env.example).
    'mail' => [
        'enabled'    => false, // set true once SMTP details below are filled in
        'host'       => 'smtp-relay.brevo.com',
        'port'       => 587,
        'encryption' => 'tls', // tls | ssl
        'username'   => '',
        'password'   => '',
        'from_email' => 'tickets@yourwebsite.com',
        'from_name'  => 'Your Brand Name',
        'reply_to'   => 'support@yourwebsite.com',
    ],

    'whatsapp' => [
        'provider'      => 'none',         // none | meta | interakt | aisensy | wati
        'template_name' => 'event_ticket', // AiSensy: the API campaign name
        'language'      => 'en',
        'meta_api_version'      => 'v21.0',
        'meta_phone_number_id'  => '',
        'meta_access_token'     => '',     // permanent System User token
        'interakt_api_key'      => '',     // base64 key from Interakt developer settings
        'aisensy_api_key'       => '',
        'wati_api_endpoint'     => '',     // WATI → API Docs, e.g. https://live-mt-server.wati.io/123456
        'wati_access_token'     => '',     // WATI → API Docs → Access Token
    ],

    // Seats are held for unpaid (pending) bookings for this many minutes.
    'hold_minutes' => 15,
    // Order attempts allowed per internet connection per 10 minutes. Gate buyers
    // usually share the venue Wi-Fi, so that limit is much higher.
    'online_orders_per_10min' => 10,
    'gate_orders_per_10min'   => 150,

    'debug' => false, // true shows errors on screen; must be false in production
];
