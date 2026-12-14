<?php

declare(strict_types=1);

namespace SkWizard;

/** One JSONL file per worker: logs/w<N>.jsonl, one line per recipient outcome. */
final class SendLog
{
    public const FINAL = ['sent', 'bounced', 'failed', 'dry_run'];

    public static function path(string $dir, int $worker): string
    {
        return "{$dir}/logs/w{$worker}.jsonl";
    }

    /** @return list<string> */
    public static function files(string $dir): array
    {
        $out = [];
        foreach (is_dir("{$dir}/logs") ? scandir("{$dir}/logs") : [] as $name) {
            if (preg_match('/^w\d+\.jsonl$/', $name)) {
                $out[] = "{$dir}/logs/{$name}";
            }
        }
        return $out;
    }

    /** @return array<string,true> recipients that already have a final outcome (skipped on Continue) */
    public static function doneEmails(string $dir): array
    {
        $done = [];
        foreach (self::files($dir) as $file) {
            $fh = fopen($file, 'rb');
            while (($line = fgets($fh)) !== false) {
                $rec = json_decode($line, true);
                if (is_array($rec) && in_array($rec['status'] ?? '', self::FINAL, true)) {
                    $done[$rec['email']] = true;
                }
            }
            fclose($fh);
        }
        return $done;
    }
}
