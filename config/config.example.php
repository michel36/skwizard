<?php
// Copy to config/config.php and edit. Secrets can come from env vars.
return [
    // One or more SMTP servers. Workers are spread across them round-robin.
    'smtp' => [
        [
            'host'       => getenv('SMTP_HOST') ?: 'mail.example.com',
            'port'       => (int) (getenv('SMTP_PORT') ?: 587),
            'encryption' => getenv('SMTP_ENCRYPTION') ?: 'tls', // tls (STARTTLS) | ssl (SMTPS/465) | none
            'username'   => getenv('SMTP_USER') ?: '',
            'password'   => getenv('SMTP_PASS') ?: '',
            'helo'       => 'mail.example.com', // must match the server's PTR / rDNS hostname
            'max_per_connection' => 100,        // reconnect after N messages on one connection
        ],
    ],

    'from'        => ['email' => 'news@example.com', 'name' => 'Example'],
    'reply_to'    => ['email' => 'support@example.com', 'name' => 'Example Support'],
    'return_path' => 'bounces@example.com', // envelope sender (MAIL FROM); should align with the From domain

    'dkim' => [
        'enabled'     => false,
        'domain'      => 'example.com',
        'selector'    => 'mail',
        'private_key' => __DIR__ . '/dkim.private',
        'passphrase'  => '',
    ],

    // Required by Gmail/Yahoo for bulk senders (RFC 8058 one-click).
    // Placeholders: {{email}}, {{email_b64}}, {{unsubscribe_token}}, {{campaign}} and any CSV column.
    'unsubscribe' => [
        'url'    => 'https://example.com/unsubscribe?e={{email_b64}}&c={{campaign}}',
        'mailto' => 'unsubscribe@example.com',
    ],

    'sending' => [
        'workers'          => 8,   // parallel processes
        'rate_per_worker'  => 5,   // messages/second per worker, 0 = unlimited
        'max_retries'      => 3,   // retries for temporary (4xx / network) failures
        'retry_base_delay' => 2,   // seconds, exponential backoff with jitter
        'timeout'          => 30,  // SMTP socket timeout, seconds
    ],

    'suppression_file' => __DIR__ . '/../lists/suppression.txt',
];
