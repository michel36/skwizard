<?php

declare(strict_types=1);

namespace SkWizard;

use PHPMailer\PHPMailer\PHPMailer;

final class RecipientList
{
    /**
     * @param array<string,true> $suppressed
     * @param array<string,true> $alreadySent
     * @return array{recipients: list<array<string,string>>, stats: array<string,int>}
     */
    public static function load(string $csvPath, array $suppressed = [], array $alreadySent = []): array
    {
        if (!is_file($csvPath)) {
            throw new \RuntimeException("Recipient list not found: {$csvPath}");
        }
        $fh = fopen($csvPath, 'rb');
        $header = fgetcsv($fh, escape: '\\');
        if ($header === false) {
            throw new \RuntimeException('Recipient list is empty');
        }
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        $header = array_map(static fn ($h) => strtolower(trim((string) $h)), $header);
        if (!in_array('email', $header, true)) {
            throw new \RuntimeException('Recipient list must have an "email" column');
        }

        $stats = ['rows' => 0, 'invalid' => 0, 'duplicate' => 0, 'suppressed' => 0, 'already_sent' => 0, 'queued' => 0];
        $seen = [];
        $rows = [];
        while (($cols = fgetcsv($fh, escape: '\\')) !== false) {
            if ($cols === [null]) {
                continue;
            }
            $stats['rows']++;
            $cols = array_pad(array_slice($cols, 0, count($header)), count($header), '');
            $row = array_combine($header, array_map(static fn ($v) => trim((string) $v), $cols));
            $email = strtolower($row['email']);
            $row['email'] = $email;

            if (!PHPMailer::validateAddress($email)) {
                $stats['invalid']++;
            } elseif (isset($seen[$email])) {
                $stats['duplicate']++;
            } elseif (isset($suppressed[$email])) {
                $stats['suppressed']++;
            } elseif (isset($alreadySent[$email])) {
                $stats['already_sent']++;
            } else {
                $seen[$email] = true;
                $rows[] = $row;
                continue;
            }
            $seen[$email] = true;
        }
        fclose($fh);

        $rows = self::interleaveByDomain($rows);
        $stats['queued'] = count($rows);

        return ['recipients' => $rows, 'stats' => $stats];
    }

    /** @return array<string,true> */
    public static function loadEmailSet(?string $path): array
    {
        if ($path === null || !is_file($path)) {
            return [];
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new \RuntimeException("Cannot read {$path}");
        }
        $set = [];
        foreach ($lines as $line) {
            $line = strtolower(trim($line));
            if ($line !== '' && $line[0] !== '#') {
                $set[$line] = true;
            }
        }
        return $set;
    }

    /**
     * Round-robin across recipient domains so no single provider (gmail, outlook...)
     * gets a burst of consecutive connections, which triggers throttling.
     *
     * @param list<array<string,string>> $rows
     * @return list<array<string,string>>
     */
    private static function interleaveByDomain(array $rows): array
    {
        $byDomain = [];
        foreach ($rows as $row) {
            $byDomain[substr(strrchr($row['email'], '@'), 1)][] = $row;
        }
        uasort($byDomain, static fn ($a, $b) => count($b) <=> count($a));
        $out = [];
        while ($byDomain) {
            foreach ($byDomain as $domain => &$list) {
                $out[] = array_shift($list);
                if (!$list) {
                    unset($byDomain[$domain]);
                }
            }
            unset($list);
        }
        return $out;
    }
}
