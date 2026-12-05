<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'name' => 'ERP',
    'env' => Env::get('APP_ENV', 'production'),
    'debug' => Env::bool('APP_DEBUG'),
    'url' => rtrim(Env::get('APP_URL', 'http://localhost:8000'), '/'),
    'secure_cookies' => Env::bool('SESSION_SECURE'),
    // Encryption key for secrets at rest (base64:...), see App\Core\Crypto.
    'app_key' => Env::get('APP_KEY', ''),
    // Trust X-Forwarded-Proto when deciding whether a request came over HTTPS.
    'trust_proxy' => Env::bool('TRUST_PROXY'),

    'database' => [
        // mysql | pgsql  (sqlite is supported for local demos only)
        'driver' => Env::get('DB_DRIVER', 'mysql'),
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => Env::get('DB_PORT', ''),
        'name' => Env::get('DB_NAME', 'erp'),
        'user' => Env::get('DB_USER', 'root'),
        'pass' => Env::get('DB_PASS', ''),
        'path' => Env::get('DB_PATH', 'storage/database.sqlite'),
    ],

    // Modules forced off for this instance, regardless of the admin toggle (comma separated keys).
    'modules_disabled' => array_filter(array_map('trim', explode(',', Env::get('MODULES_DISABLED', '')))),

    // Outgoing e-mail (password reset). SMTP when MAIL_HOST is set, otherwise PHP mail().
    'mail' => [
        'host' => Env::get('MAIL_HOST', ''),
        'port' => (int) Env::get('MAIL_PORT', '465'),
        'encryption' => Env::get('MAIL_ENCRYPTION', 'ssl'),   // ssl (465) | tls (587, STARTTLS)
        'username' => Env::get('MAIL_USERNAME', ''),
        'password' => Env::get('MAIL_PASSWORD', ''),
        'from' => Env::get('MAIL_FROM', ''),
        'from_name' => Env::get('MAIL_FROM_NAME', 'ERP'),
    ],

    'uploads' => [
        'path' => BASE_PATH . '/storage/uploads',
        'max_bytes' => 5 * 1024 * 1024,
        'mimes' => [
            'application/pdf' => 'pdf',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ],
    ],
];
