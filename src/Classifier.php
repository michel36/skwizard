<?php

declare(strict_types=1);

namespace SkWizard;

/** Sorts SMTP failures into what to do about them. */
final class Classifier
{
    public const SMTP = 'smtp';         // connection/TLS problem: pause SMTP briefly, requeue
    public const AUTH = 'auth';         // login rejected: pause SMTP longer, requeue
    public const THROTTLE = 'throttle'; // rate limited / quota: pause SMTP, requeue
    public const BLOCKED = 'blocked';   // blocklist / reputation / spam: pause SMTP long, requeue
    public const BOUNCE = 'bounce';     // recipient does not exist: suppress, never retry
    public const SOFT = 'soft';         // other temporary error: retry
    public const FAILED = 'failed';     // other permanent error: give up on this message

    private const BLOCK_WORDS = '/block|blacklist|black list|spamhaus|spamcop|barracuda|\brbl\b|dnsbl|reputation|listed|banned|\bspam|abuse|poor|suspicious/i';
    private const RATE_WORDS = '/rate|too many|throttl|limit|exceed|quota|slow down|try again later|deferred|too fast/i';

    /** Hard bounce: the mailbox or domain does not exist (5.1.x, 5.2.1), not policy rejections like 5.7.1 relay denied. */
    private const MAILBOX_GONE = '/\b5\.1\.[0-9]{1,3}\b|\b5\.2\.1\b|(user|recipient|mailbox|address|account) unknown|unknown (user|recipient|mailbox|address|account)|no such user|no such (mailbox|recipient)|mailbox (unavailable|not found|does not exist)|does not exist|address rejected|invalid (recipient|mailbox|address)|recipient not found|account (disabled|has been disabled)/i';

    /** Policy (5.7.x) or sender-side problems: the recipient address itself may be fine. */
    private const NOT_RECIPIENT = '/\b5\.7\.[0-9]{1,3}\b|sender|relay/i';

    public static function classify(int $code, string $message, bool $recipientStage = false): string
    {
        if (in_array($code, [530, 534, 535, 538, 454], true) || stripos($message, 'authenticate') !== false) {
            return self::AUTH;
        }
        if ($code === 0) {
            return self::SMTP;
        }
        if ($code === 421 || preg_match(self::RATE_WORDS, $message) && $code >= 400) {
            return preg_match(self::BLOCK_WORDS, $message) ? self::BLOCKED : self::THROTTLE;
        }
        if ($code >= 400 && preg_match(self::BLOCK_WORDS, $message)) {
            return self::BLOCKED;
        }
        if ($code >= 500) {
            return $recipientStage && preg_match(self::MAILBOX_GONE, $message) && !preg_match(self::NOT_RECIPIENT, $message) ? self::BOUNCE : self::FAILED;
        }
        return self::SOFT;
    }

    /** Seconds an SMTP is paused for, doubling on consecutive failures (max 8x). */
    public static function pauseSeconds(string $kind, int $consecutive, array $sending): int
    {
        $base = match ($kind) {
            self::AUTH => 1800,
            self::THROTTLE => 60 * (int) $sending['throttle_pause_min'],
            self::BLOCKED => 60 * (int) $sending['block_pause_min'],
            default => 120,
        };
        return $base * (2 ** min(3, max(0, $consecutive - 1)));
    }
}
