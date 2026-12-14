<?php

declare(strict_types=1);

namespace SkWizard;

/** Pause / stop flags for a running job (plain files: cheap to check before every message). */
final class Control
{
    public static function pause(string $dir, string $reason = ''): void
    {
        file_put_contents("{$dir}/paused.flag", $reason);
    }

    public static function resume(string $dir): void
    {
        @unlink("{$dir}/paused.flag");
    }

    public static function stop(string $dir, string $reason = ''): void
    {
        if (!is_file("{$dir}/stop.flag")) {
            file_put_contents("{$dir}/stop.flag", $reason);
        }
    }

    public static function clear(string $dir): void
    {
        @unlink("{$dir}/paused.flag");
        @unlink("{$dir}/stop.flag");
    }

    public static function paused(string $dir): bool
    {
        clearstatcache(false, "{$dir}/paused.flag");
        return is_file("{$dir}/paused.flag");
    }

    public static function pauseReason(string $dir): string
    {
        return trim((string) @file_get_contents("{$dir}/paused.flag"));
    }

    public static function stopped(string $dir): bool
    {
        clearstatcache(false, "{$dir}/stop.flag");
        return is_file("{$dir}/stop.flag");
    }

    public static function stopReason(string $dir): string
    {
        return trim((string) @file_get_contents("{$dir}/stop.flag"));
    }
}
