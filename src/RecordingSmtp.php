<?php

declare(strict_types=1);

namespace SkWizard;

use PHPMailer\PHPMailer\SMTP;

/** Keeps the reply of the last failed command and of every RCPT (PHPMailer clears them on RSET). */
final class RecordingSmtp extends SMTP
{
    /** @var array{code:int, reply:string}|null */
    public ?array $lastFailure = null;
    /** @var array<string, array{ok:bool, code:int, reply:string}> */
    public array $rcpt = [];

    public function recipient($address, $dsn = '')
    {
        $this->lastFailure = null;
        $ok = parent::recipient($address, $dsn);
        $this->rcpt[strtolower($address)] = ['ok' => $ok, 'code' => $ok ? 250 : (int) ($this->lastFailure['code'] ?? 0), 'reply' => $ok ? '' : (string) ($this->lastFailure['reply'] ?? '')];
        return $ok;
    }

    protected function sendCommand($command, $commandstring, $expect)
    {
        $ok = parent::sendCommand($command, $commandstring, $expect);
        if (!$ok) {
            $this->lastFailure = ['code' => (int) substr($this->last_reply, 0, 3), 'reply' => trim($this->last_reply)];
        }
        return $ok;
    }
}
