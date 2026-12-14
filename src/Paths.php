<?php

declare(strict_types=1);

namespace SkWizard;

final class Paths
{
    public static function root(): string
    {
        return dirname(__DIR__);
    }

    /** Per-user data dir: %APPDATA%\SK-Wizard on Windows, ~/.skwizard elsewhere (override: SKWIZARD_DATA). */
    public static function data(): string
    {
        static $dir = null;
        if ($dir !== null) {
            return $dir;
        }
        $dir = getenv('SKWIZARD_DATA') ?: null;
        if ($dir === null && PHP_OS_FAMILY === 'Windows') {
            $base = getenv('APPDATA') ?: getenv('LOCALAPPDATA')
                ?: ((getenv('USERPROFILE') ?: '') !== '' ? getenv('USERPROFILE') . '\\AppData\\Roaming' : null);
            $dir = $base !== null ? $base . '\\SK-Wizard' : self::root() . '/data';
        }
        $dir ??= (getenv('HOME') ?: self::root()) . '/.skwizard';
        self::ensureDir($dir);
        return $dir;
    }

    public static function jobs(): string
    {
        $dir = self::data() . '/jobs';
        self::ensureDir($dir);
        return $dir;
    }

    public static function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            $old = umask(0077);
            @mkdir($dir, 0700, true);
            umask($old);
            if (!is_dir($dir)) {
                throw new \RuntimeException("Cannot create folder {$dir}");
            }
        }
    }
}
