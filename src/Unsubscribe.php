<?php

declare(strict_types=1);

namespace SkWizard;

/**
 * Signed unsubscribe links: only the real recipient (who received the link) can unsubscribe their address.
 */
final class Unsubscribe
{
    public static function encodeEmail(string $email): string
    {
        return rtrim(strtr(base64_encode($email), '+/', '-_'), '=');
    }

    public static function decodeEmail(string $b64): ?string
    {
        $email = base64_decode(strtr($b64, '-_', '+/'), true);
        return $email === false ? null : strtolower(trim($email));
    }

    public static function token(string $email, string $key): string
    {
        return substr(hash_hmac('sha256', strtolower($email), $key), 0, 24);
    }

    public static function verify(string $email, string $token, string $key): bool
    {
        return $key !== '' && hash_equals(self::token($email, $key), $token);
    }

    /** Appends to the suppression file (idempotent). */
    public static function suppress(string $file, string $email): void
    {
        $email = strtolower(trim($email));
        if (isset(RecipientList::loadEmailSet($file)[$email])) {
            return;
        }
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, $email . "\n", FILE_APPEND | LOCK_EX);
    }
}
