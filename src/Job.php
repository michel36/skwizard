<?php

declare(strict_types=1);

namespace SkWizard;

/**
 * A send job lives in <data>/jobs/<id>/:
 *   job.json         settings snapshot + message
 *   recipients.jsonl cleaned recipient list
 *   queue.jsonl      recipients still to send (rebuilt on every start/continue)
 *   state.json       shared queue state (see Queue)
 *   status.json      progress written by the coordinator
 *   logs/w<N>.jsonl  per-worker results
 */
final class Job
{
    public static function create(array $settings, array $message, array $rows, array $stats, ?int $startAt = null, bool $dryRun = false): string
    {
        $smtps = array_values(array_filter($settings['smtps'], static fn ($x) => !empty($x['enabled'])));
        if (!$smtps && !$dryRun) {
            throw new \RuntimeException('Add at least one enabled SMTP server first.');
        }
        if (!$rows) {
            throw new \RuntimeException('No valid recipients to send to.');
        }
        $id = date('Ymd-His') . '-' . bin2hex(random_bytes(2));
        $dir = Paths::jobs() . '/' . $id;
        Paths::ensureDir("{$dir}/logs");

        unset($settings['token']);
        $settings['smtps'] = $smtps;
        JsonFile::write("{$dir}/job.json", [
            'id' => $id,
            'name' => mb_substr(trim((string) $message['subject']), 0, 80),
            'created_at' => time(),
            'start_at' => $startAt,
            'dry_run' => $dryRun,
            'total' => count($rows),
            'stats' => $stats,
            'message' => $message,
            'suppression_file' => Settings::suppressionFile(),
            'settings' => $settings,
        ]);

        $fh = fopen("{$dir}/recipients.jsonl", 'wb');
        foreach ($rows as $row) {
            $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            if (fwrite($fh, $line) !== strlen($line)) {
                throw new \RuntimeException('Cannot write recipient list (disk full?)');
            }
        }
        fclose($fh);
        JsonFile::write("{$dir}/status.json", ['id' => $id, 'state' => 'starting', 'total' => count($rows), 'updated_at' => time()]);
        return $dir;
    }

    public static function dir(string $id): string
    {
        if (!preg_match('/^[0-9A-Za-z-]{1,64}$/', $id) || !is_dir(Paths::jobs() . '/' . $id)) {
            throw new \RuntimeException('Unknown job');
        }
        return Paths::jobs() . '/' . $id;
    }

    public static function load(string $dir): array
    {
        $job = JsonFile::read("{$dir}/job.json");
        if (!$job) {
            throw new \RuntimeException("Invalid job folder: {$dir}");
        }
        return $job;
    }

    /** Status as last written by the coordinator; marks dead coordinators as interrupted. */
    public static function status(string $dir): array
    {
        $st = JsonFile::read("{$dir}/status.json");
        $active = in_array($st['state'] ?? '', ['starting', 'running', 'paused', 'waiting', 'stopping'], true);
        if ($active && time() - (int) ($st['updated_at'] ?? 0) > 15) {
            $st['state'] = 'interrupted';
            $st['note'] = 'Sending was interrupted (app closed?). Press Continue to resume.';
        }
        return $st;
    }

    public static function isActive(array $status): bool
    {
        return in_array($status['state'] ?? '', ['starting', 'running', 'paused', 'waiting', 'stopping'], true);
    }

    /** @return list<array> newest first */
    public static function all(): array
    {
        $out = [];
        $ids = array_filter(scandir(Paths::jobs()) ?: [], static fn ($n) => $n[0] !== '.' && is_file(Paths::jobs() . "/{$n}/job.json"));
        rsort($ids);
        foreach ($ids as $id) {
            $dir = Paths::jobs() . '/' . $id;
            $job = self::load($dir);
            $out[] = [
                'id' => $id,
                'name' => $job['name'],
                'created_at' => $job['created_at'],
                'total' => $job['total'],
                'dry_run' => $job['dry_run'],
                'status' => array_diff_key(self::status($dir), ['recent' => 1]),
            ];
        }
        return $out;
    }

    public static function delete(string $id): void
    {
        $dir = self::dir($id);
        if (self::isActive(self::status($dir))) {
            throw new \RuntimeException('Stop the job before deleting it.');
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
