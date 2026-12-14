#!/usr/bin/env php
<?php

declare(strict_types=1);

// Generates a 2048-bit DKIM key pair and prints the DNS TXT record to publish.
// Usage: php bin/dkim-keygen.php example.com [selector]

$domain = $argv[1] ?? null;
$selector = $argv[2] ?? 'mail';
if ($domain === null) {
    fwrite(STDERR, "Usage: php bin/dkim-keygen.php example.com [selector]\n");
    exit(1);
}
$path = dirname(__DIR__) . '/config/dkim.private';
if (is_file($path)) {
    fwrite(STDERR, "{$path} already exists; remove it first to regenerate.\n");
    exit(1);
}

$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $private);
file_put_contents($path, $private);
chmod($path, 0600);

$public = openssl_pkey_get_details($key)['key'];
$public = preg_replace('/-----[^-]+-----|\s+/', '', $public);

echo "Private key written to config/dkim.private\n\n";
echo "Add this DNS TXT record:\n";
echo "  Name:  {$selector}._domainkey.{$domain}\n";
echo "  Value: v=DKIM1; k=rsa; p={$public}\n\n";
echo "Then set dkim.enabled = true, domain = {$domain}, selector = {$selector} in config/config.php\n";
