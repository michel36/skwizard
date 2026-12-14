#!/usr/bin/env php
<?php

declare(strict_types=1);

// Usage: php bin/check-dns.php example.com [--selector=mail] [--ip=SERVER_IP]

use SkWizard\DnsCheck;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = [];
$positional = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(selector|ip)=(.+)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        $positional[] = $arg;
    }
}
if (!isset($positional[0])) {
    fwrite(STDERR, "Usage: php bin/check-dns.php example.com [--selector=mail] [--ip=SERVER_IP]\n");
    exit(1);
}
$problems = 0;
foreach (DnsCheck::run($positional[0], $opts['selector'] ?? 'mail', $opts['ip'] ?? null) as $r) {
    $problems += $r['ok'] ? 0 : 1;
    printf("%-6s %-7s %s\n", $r['ok'] ? '[OK]' : '[FAIL]', $r['label'], $r['detail']);
}
echo $problems ? "\n{$problems} problem(s) found.\n" : "\nAll checks passed.\n";
exit($problems ? 1 : 0);
