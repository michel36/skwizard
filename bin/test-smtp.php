#!/usr/bin/env php
<?php

declare(strict_types=1);

use SkWizard\Config;
use SkWizard\SmtpTester;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['config:', 'to:']);
$cfg = Config::load($opts['config'] ?? dirname(__DIR__) . '/config/config.php');
$ok = true;
foreach ($cfg['smtp'] as $i => $s) {
    $label = "#{$i} {$s['host']}:{$s['port']} ({$s['encryption']})";
    $err = SmtpTester::test($s, $cfg['from'], $opts['to'] ?? null, $cfg['return_path'] ?? null);
    $ok = $ok && $err === null;
    echo $err === null ? "[OK]   {$label}" . (!empty($opts['to']) ? " test message sent to {$opts['to']}" : ' connected') . "\n" : "[FAIL] {$label}: {$err}\n";
}
exit($ok ? 0 : 1);
