<?php

declare(strict_types=1);

namespace SkWizard;

final class Dkim
{
    /** Generates a 2048-bit key at $path and returns the DNS TXT value. */
    public static function generate(string $path): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false) {
            throw new \RuntimeException('openssl_pkey_new failed: ' . openssl_error_string());
        }
        openssl_pkey_export($key, $private);
        $umask = umask(0077);
        try {
            if (file_put_contents($path, $private) === false) {
                throw new \RuntimeException("Cannot write {$path}");
            }
        } finally {
            umask($umask);
        }
        chmod($path, 0600);
        return self::dnsValue($path);
    }

    public static function dnsValue(string $path): string
    {
        $key = openssl_pkey_get_private((string) file_get_contents($path));
        if ($key === false) {
            throw new \RuntimeException("Invalid DKIM private key: {$path}");
        }
        $public = preg_replace('/-----[^-]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
        return "v=DKIM1; k=rsa; p={$public}";
    }
}
