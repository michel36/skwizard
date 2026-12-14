<?php

declare(strict_types=1);

namespace SkWizard;

final class Settings
{
    public static function defaults(): array
    {
        return [
            'sender' => ['name' => '', 'email' => '', 'reply_to' => '', 'return_path' => ''],
            'smtps' => [],
            'sending' => [
                'threads' => 4,           // parallel connections in total
                'rotate_every' => 0,      // switch to the next SMTP after N emails, 0 = use all SMTPs together
                'batch_size' => 0,        // pause after every N emails, 0 = no pause
                'batch_pause' => 0,       // seconds
                'bcc_per_email' => 1,     // recipients per message
                'bcc_to' => '',           // visible To: when bcc_per_email > 1 (default: sender email)
                'max_retries' => 2,
                'retry_base_delay' => 2,
                'timeout' => 30,
                'throttle_pause_min' => 5,
                'block_pause_min' => 60,
                'skip_roles' => true,
                'suppress_bounces' => true,
                'bounce_guard' => true,
            ],
            'unsubscribe' => ['url' => '', 'mailto' => ''],
            'dkim' => ['enabled' => false, 'domain' => '', 'selector' => 'skw', 'private_key' => ''],
            'timezone' => '',
            'token' => '',
            'app_key' => '',
        ];
    }

    public static function smtpDefaults(): array
    {
        return [
            'id' => '', 'label' => '', 'host' => '', 'port' => 587, 'encryption' => 'tls',
            'username' => '', 'password' => '', 'helo' => '',
            'per_second' => 0, 'daily_limit' => 0,
            'warmup' => false, 'warmup_start' => 50, 'warmup_increase' => 30,
            'enabled' => true,
        ];
    }

    public static function path(): string
    {
        return Paths::data() . '/settings.json';
    }

    public static function load(): array
    {
        $s = self::normalize(JsonFile::read(self::path()));
        if ($s['token'] === '' || $s['app_key'] === '') {
            $s['token'] = $s['token'] ?: bin2hex(random_bytes(16));
            $s['app_key'] = $s['app_key'] ?: bin2hex(random_bytes(32));
            self::save($s);
        }
        if ($s['timezone'] !== '' && in_array($s['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            date_default_timezone_set($s['timezone']);
        }
        return $s;
    }

    public static function save(array $s): void
    {
        JsonFile::write(self::path(), self::normalize($s));
    }

    public static function normalize(array $s): array
    {
        $d = self::defaults();
        $out = [];
        foreach ($d as $k => $v) {
            $out[$k] = is_array($v) && $k !== 'smtps'
                ? array_merge($v, array_intersect_key((array) ($s[$k] ?? []), $v))
                : ($s[$k] ?? $v);
        }
        $out['smtps'] = array_values(array_map(static function ($x): array {
            $x = array_merge(self::smtpDefaults(), array_intersect_key((array) $x, self::smtpDefaults()));
            $x['id'] = $x['id'] ?: bin2hex(random_bytes(4));
            $x['port'] = (int) $x['port'];
            $x['per_second'] = max(0, (float) $x['per_second']);
            $x['daily_limit'] = max(0, (int) $x['daily_limit']);
            $x['warmup'] = (bool) $x['warmup'];
            $x['warmup_start'] = max(1, (int) $x['warmup_start']);
            $x['warmup_increase'] = max(0, (int) $x['warmup_increase']);
            $x['enabled'] = (bool) $x['enabled'];
            $x['label'] = $x['label'] ?: ($x['username'] ?: $x['host']);
            return $x;
        }, (array) $out['smtps']));
        foreach (['threads' => [1, 200], 'rotate_every' => [0, PHP_INT_MAX], 'batch_size' => [0, PHP_INT_MAX],
                  'batch_pause' => [0, 86400 * 7], 'bcc_per_email' => [1, 500], 'max_retries' => [0, 10],
                  'retry_base_delay' => [0, 600], 'timeout' => [5, 300], 'throttle_pause_min' => [0, 1440],
                  'block_pause_min' => [0, 10080]] as $k => [$min, $max]) {
            $out['sending'][$k] = min($max, max($min, (int) $out['sending'][$k]));
        }
        foreach (['skip_roles', 'suppress_bounces', 'bounce_guard'] as $k) {
            $out['sending'][$k] = (bool) $out['sending'][$k];
        }
        $out['dkim']['enabled'] = (bool) $out['dkim']['enabled'];
        return $out;
    }

    public static function suppressionFile(): string
    {
        return Paths::data() . '/suppression.txt';
    }
}
