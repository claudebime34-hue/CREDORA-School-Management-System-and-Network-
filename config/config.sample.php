<?php
/**
 * CREDORA configuration.
 * Copy this file to config/config.php (the installer does it for you) and adjust.
 * Secrets must stay out of source control (SRS 13.3).
 */
return [
    'app_name'   => 'CREDORA',
    'tagline'    => 'Smarter Schools. Better Management',
    // Full public URL of the app WITHOUT trailing slash, e.g. http://localhost/eduvora
    'base_url'   => 'http://localhost/eduvora',
    'env'        => 'development',          // development | staging | production
    'timezone'   => 'Africa/Douala',
    'default_language' => 'en',
    'app_key'    => 'CHANGE_ME_TO_A_LONG_RANDOM_STRING', // used to sign tokens and links

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'eduvora',
        'user' => 'root',
        'pass' => '',
    ],

    // Mail: 'log' writes to storage/logs/mail.log; 'smtp' sends through a real mailbox (recommended); 'mail' uses PHP mail()
    'mail' => [
        'driver'    => 'log',
        'from'      => 'no-reply@credora.cm',
        'from_name' => 'CREDORA',
        // encryption: 'tls' (STARTTLS, usually port 587) or 'ssl' (port 465). Gmail needs an "app password".
        'smtp'      => ['host' => '', 'port' => 587, 'encryption' => 'tls', 'user' => '', 'pass' => ''],
    ],

    // Production safety. https: redirect to HTTPS, secure cookies, HSTS (enable once the site has a certificate).
    // trust_proxy: honour X-Forwarded-Proto from a reverse proxy or Cloudflare.
    // backup: daily database dump into storage/backups (needs the mysqldump program), keeping the last N days.
    'security_https' => false,
    'trust_proxy'    => false,
    'backup' => ['enabled' => false, 'mysqldump' => 'mysqldump', 'keep_days' => 14],

    // USSD for parents without smartphones (Africa's Talking). Callback URL to register with the provider:
    //   BASE_URL/index.php?r=api/ussd&key=<key>
    'ussd' => ['enabled' => false, 'key' => ''],

    // SMS to parents. driver: 'log' (test: storage/logs/sms.log) | 'httpsms' (your Android phone + SIM) | 'twilio' | 'africastalking'
    'sms' => [
        'driver' => 'log', 'sender' => 'CREDORA', 'country_code' => '237',
        'httpsms' => ['api_key' => '', 'from' => ''],
        'twilio' => ['sid' => '', 'token' => '', 'from' => ''],
        'africastalking' => ['username' => '', 'api_key' => '', 'from' => ''],
    ],
    // WhatsApp alerts. driver: 'log' | 'twilio' (from: 'whatsapp:+…') | 'meta' (WhatsApp Cloud API; business-initiated
    // messages need an approved template with one {{1}} body parameter, e.g. 'credora_alert')
    'whatsapp' => [
        'driver' => 'log',
        'twilio' => ['from' => ''],
        'meta' => ['token' => '', 'phone_id' => '', 'template' => 'credora_alert', 'language' => 'en'],
    ],
    // Push notifications. Browsers/PWA use Web Push (keys are generated automatically in storage/keys).
    // The Android apps use Firebase Cloud Messaging: set the path of the Firebase service-account JSON file.
    'push' => [
        'subject' => 'mailto:support@credora.cm',
        'fcm_service_account' => '',
    ],

    // Mobile Money via Campay (MTN MoMo + Orange Money aggregator). mode: sandbox | live | simulate
    'payments' => [
        'provider'       => 'campay',
        'mode'           => 'simulate',     // 'simulate' lets you test the full flow offline
        'campay_base'    => 'https://demo.campay.net/api',
        'campay_user'    => '',
        'campay_pass'    => '',
        'webhook_secret' => 'CHANGE_ME_WEBHOOK_SECRET',
    ],

    // AI gateway (SRS 8). provider: none | openai | anthropic (any OpenAI-compatible endpoint works with 'openai')
    'ai' => [
        'provider'  => 'none',              // 'none' => built-in offline drafting templates (manual fallback)
        'api_key'   => '',
        'model'     => 'gpt-4o-mini',
        'endpoint'  => 'https://api.openai.com/v1/chat/completions',
        'timeout'   => 30,
        'credit_cost_usd' => 0.002,
    ],

    // Timetable solver: 'php' (built-in) or 'ortools' (Python CP-SAT service in /solver)
    'solver' => [
        'engine'   => 'php',
        'url'      => 'http://127.0.0.1:8765/solve',
        'token'    => 'CHANGE_ME_SOLVER_TOKEN',
        'time_limit' => 20,
    ],

    'uploads' => [
        'max_bytes' => 10 * 1024 * 1024,
        'allowed'   => ['jpg','jpeg','png','gif','webp','pdf','doc','docx','ppt','pptx','xls','xlsx','txt','mp4','mp3','m4a','webm'],
    ],

    'security' => [
        'max_login_attempts' => 5,
        'lockout_minutes'    => 15,
        'session_idle_minutes' => 120,
        'launch_token_ttl'   => 60,   // My School launch token lifetime in seconds
    ],
];
