<?php

declare(strict_types=1);

namespace SkWizard;

/** Session-level SMTP failure (connect, auth, MAIL FROM, DATA) with the server's reply code. */
final class SmtpFailure extends \RuntimeException
{
    public function __construct(string $message, public readonly int $smtpCode)
    {
        parent::__construct($message);
    }
}
