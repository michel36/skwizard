<?php

declare(strict_types=1);

namespace SkWizard;

use PHPMailer\PHPMailer\PHPMailer;

final class SmtpTester
{
    /** Connects (and authenticates); optionally sends a test message. Returns null on success, else the error. */
    public static function test(array $server, ?array $from = null, ?string $to = null, ?string $returnPath = null): ?string
    {
        $m = new PHPMailer(true);
        $m->isSMTP();
        $m->Host = $server['host'];
        $m->Port = (int) ($server['port'] ?? 587);
        $m->SMTPAuth = ($server['username'] ?? '') !== '';
        $m->Username = $server['username'] ?? '';
        $m->Password = $server['password'] ?? '';
        $m->SMTPSecure = match ($server['encryption'] ?? 'tls') {
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            'none' => '',
            default => PHPMailer::ENCRYPTION_STARTTLS,
        };
        if (($server['encryption'] ?? '') === 'none') {
            $m->SMTPAutoTLS = false;
        }
        $m->Timeout = 15;
        if (!empty($server['helo'])) {
            $m->Helo = $server['helo'];
        }
        try {
            $m->smtpConnect();
            if ($to !== null && $to !== '' && $from !== null) {
                $m->setFrom($from['email'], $from['name'] ?? '');
                $m->Sender = $returnPath ?: $from['email'];
                $m->addAddress($to);
                $m->Subject = "SK-Wizard SMTP test via {$server['host']}";
                $m->Body = 'This is a test message sent at ' . date('c') . " via {$server['host']}.";
                $m->send();
            }
            $m->smtpClose();
            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }
}
