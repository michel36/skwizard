<?php

declare(strict_types=1);

namespace SkWizard;

final class Launcher
{
    /** PHP CLI binary (php-win.exe on Windows: no console window). */
    public static function php(): string
    {
        $dir = dirname(PHP_BINARY);
        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['php-win.exe', 'php.exe'] as $f) {
                if (is_file("{$dir}/{$f}")) {
                    return "{$dir}\\{$f}";
                }
            }
            return PHP_BINARY;
        }
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'cli-server') {
            return PHP_BINARY;
        }
        return is_file("{$dir}/php") ? "{$dir}/php" : 'php';
    }

    /** Child process tied to the caller (used by the coordinator for workers). */
    public static function spawn(array $cmd, string $logFile)
    {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Cannot start worker process');
        }
        return $proc;
    }

    /** Background process that outlives the current request (used by the UI for the coordinator). */
    public static function detach(array $cmd, string $logFile): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $line = implode(' ', array_map(static fn ($a) => '"' . str_replace('"', '', $a) . '"', $cmd));
            if (class_exists('COM')) {
                // WScript.Shell.Run does not inherit our CGI pipes, so the HTTP request returns immediately.
                $shell = new \COM('WScript.Shell');
                $shell->Run('cmd /C "' . $line . ' >> "' . $logFile . '" 2>&1"', 0, false);
                return;
            }
            pclose(popen('start "" /B ' . $line . ' >> "' . $logFile . '" 2>&1', 'r'));
            return;
        }
        exec('nohup ' . implode(' ', array_map('escapeshellarg', $cmd)) . ' >> ' . escapeshellarg($logFile) . ' 2>&1 &');
    }
}
