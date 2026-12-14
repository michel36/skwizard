<?php

declare(strict_types=1);

namespace SkWizard;

final class Config
{
    public static function load(string $path): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException("Config not found: {$path} (copy config/config.example.php to config/config.php)");
        }
        $cfg = require $path;
        if (!is_array($cfg)) {
            throw new \RuntimeException('Config file must return an array');
        }
        if (empty($cfg['smtp']) || !is_array($cfg['smtp'])) {
            throw new \RuntimeException('Config: at least one entry in "smtp" is required');
        }
        if (empty($cfg['from']['email'])) {
            throw new \RuntimeException('Config: "from.email" is required');
        }
        $cfg['sending'] = array_merge([
            'workers' => 8,
            'rate_per_worker' => 5,
            'max_retries' => 3,
            'retry_base_delay' => 2,
            'timeout' => 30,
        ], $cfg['sending'] ?? []);

        return $cfg;
    }
}
