#!/usr/bin/env php
<?php

declare(strict_types=1);

// Tests every SMTP server saved in the desktop app. Usage: php bin/test-smtp.php [--to=you@example.com]

use SkWizard\Settings;
use SkWizard\SmtpTester;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['to:']);
$s = Settings::load();
if (!$s['smtps']) {
    fwrite(STDERR, "No SMTP servers saved. Add them in the SK-Wizard app first.\n");
    exit(1);
}
$failed = 0;
foreach ($s['smtps'] as $server) {
    $err = SmtpTester::test($server, ['email' => $s['sender']['email'], 'name' => $s['sender']['name']], $opts['to'] ?? null, $s['sender']['return_path'] ?: null);
    printf("%-30s %s\n", "{$server['label']} ({$server['host']}:{$server['port']})", $err === null ? 'OK' : "FAILED: {$err}");
    $failed += $err !== null ? 1 : 0;
}
exit($failed ? 1 : 0);
