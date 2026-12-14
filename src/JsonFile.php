<?php

declare(strict_types=1);

namespace SkWizard;

/**
 * JSON files shared between processes. Everything goes through flock and is
 * rewritten in place (rename-over is unreliable on Windows while a reader has the file open).
 */
final class JsonFile
{
    public static function read(string $path, array $default = []): array
    {
        if (!is_file($path)) {
            return $default;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return $default;
        }
        flock($fh, LOCK_SH);
        $raw = stream_get_contents($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : $default;
    }

    public static function write(string $path, array $data): void
    {
        self::update($path, static function (array &$current) use ($data): void {
            $current = $data;
        });
    }

    /**
     * Read-modify-write under an exclusive lock.
     *
     * @template T
     * @param callable(array &$data): T $fn
     * @return T
     */
    public static function update(string $path, callable $fn): mixed
    {
        $old = umask(0077);
        $fh = fopen($path, 'c+b');
        umask($old);
        if ($fh === false) {
            throw new \RuntimeException("Cannot open {$path}");
        }
        try {
            flock($fh, LOCK_EX);
            $data = json_decode((string) stream_get_contents($fh), true);
            $data = is_array($data) ? $data : [];
            $result = $fn($data);
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            rewind($fh);
            ftruncate($fh, 0);
            if (fwrite($fh, $json) !== strlen($json) || !fflush($fh)) {
                throw new \RuntimeException("Cannot write {$path} (disk full?)");
            }
            return $result;
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
