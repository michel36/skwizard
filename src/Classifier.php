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

    /** Hard-bounce wording, used when the reply has no enhanced status code. */
    private const MAILBOX_GONE = '/(user|recipient|mailbox|address|account) unknown|unknown (user|recipient|mailbox|address|account)|no such user|no such (mailbox|recipient)|mailbox (unavailable|not found|does not exist)|does not exist|address rejected|invalid (recipient|mailbox|address)|recipient not found|account (disabled|has been disabled)/i';

    /** Sender-side or relay problems: the recipient address itself may be fine. */
    private const NOT_RECIPIENT = '/\bsender\b|relay(ing)? (access )?(is )?(denied|refused|prohibited|disabled|not (allowed|permitted|authori[sz]ed))|(not (allowed|permitted|authori[sz]ed)|unable|cannot|can.t) to relay|(do|does) not relay/i';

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
            return $recipientStage && self::mailboxGone($message) ? self::BOUNCE : self::FAILED;
        }
        return self::SOFT;
    }

    /** True when a RCPT rejection means the recipient mailbox or domain does not exist (5.1.x except sender codes 5.1.7/5.1.8, or 5.2.1). */
    private static function mailboxGone(string $message): bool
    {
        $text = preg_replace('/\S+@\S+/', '', $message);
        if (preg_match(self::NOT_RECIPIENT, $text)) {
            return false;
        }
        if (preg_match('/(?<![\d.])5\.(\d)\.(\d{1,3})(?![\d.])/', $text, $m)) {
            return ($m[1] === '1' && !in_array($m[2], ['7', '8'], true)) || "{$m[1]}.{$m[2]}" === '2.1';
        }
        return (bool) preg_match(self::MAILBOX_GONE, $text);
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
