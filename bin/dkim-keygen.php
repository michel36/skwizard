#!/usr/bin/env php
<?php

declare(strict_types=1);

// Usage: php bin/dkim-keygen.php example.com [selector]

use SkWizard\Dkim;

require dirname(__DIR__) . '/vendor/autoload.php';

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
$value = Dkim::generate($path);
echo "Private key written to config/dkim.private\n\nAdd this DNS TXT record:\n";
echo "  Name:  {$selector}._domainkey.{$domain}\n  Value: {$value}\n\n";
echo "Then set dkim.enabled = true, domain = {$domain}, selector = {$selector} in config/config.php\n";
