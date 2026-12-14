#!/usr/bin/env php
<?php

declare(strict_types=1);

use SkWizard\Config;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['config:', 'to:', 'debug']);
$cfg = Config::load($opts['config'] ?? dirname(__DIR__) . '/config/config.php');
$ok = true;

foreach ($cfg['smtp'] as $i => $s) {
    $m = new PHPMailer(true);
    $m->isSMTP();
    $m->Host = $s['host'];
    $m->Port = (int) $s['port'];
    $m->SMTPAuth = ($s['username'] ?? '') !== '';
    $m->Username = $s['username'] ?? '';
    $m->Password = $s['password'] ?? '';
    $m->SMTPSecure = match ($s['encryption'] ?? 'tls') {
        'ssl' => PHPMailer::ENCRYPTION_SMTPS,
        'none' => '',
        default => PHPMailer::ENCRYPTION_STARTTLS,
    };
    if (($s['encryption'] ?? '') === 'none') {
        $m->SMTPAutoTLS = false;
    }
    $m->Timeout = 15;
    if (!empty($s['helo'])) {
        $m->Helo = $s['helo'];
    }
    if (isset($opts['debug'])) {
        $m->SMTPDebug = SMTP::DEBUG_SERVER;
    }

    $label = "#{$i} {$s['host']}:{$s['port']} ({$s['encryption']})";
    try {
        $m->smtpConnect();
        echo "[OK]   {$label} connected" . ($m->SMTPAuth ? ' + authenticated' : '') . "\n";
        if (!empty($opts['to'])) {
            $m->setFrom($cfg['from']['email'], $cfg['from']['name'] ?? '');
            $m->Sender = $cfg['return_path'] ?? $cfg['from']['email'];
            $m->addAddress($opts['to']);
            $m->Subject = "SMTP test via {$s['host']}";
            $m->Body = "This is a test message sent at " . date('c') . " via {$s['host']}.";
            $m->send();
            echo "[OK]   {$label} test message sent to {$opts['to']}\n";
        }
        $m->smtpClose();
    } catch (\Throwable $e) {
        $ok = false;
        echo "[FAIL] {$label}: {$e->getMessage()}\n";
    }
}
exit($ok ? 0 : 1);
