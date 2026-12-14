<?php

declare(strict_types=1);

namespace SkWizard;

use PHPMailer\PHPMailer\PHPMailer;

final class RecipientList
{
    /** Addresses that complain or trap: sending to them hurts SMTP reputation. */
    private const ROLES = ['abuse', 'postmaster', 'hostmaster', 'noc', 'security', 'mailer-daemon', 'noreply', 'no-reply', 'donotreply', 'do-not-reply', 'spam'];

    public static function fromFile(string $path): array
    {
        $text = @file_get_contents($path);
        if ($text === false) {
            throw new \RuntimeException("Cannot read recipient list: {$path}");
        }
        return self::parseText($text);
    }

    /**
     * Accepts a CSV with a header row containing "email" (any other columns become {{placeholders}}),
     * or plain lines: "email", "email,name", "name <email>", separated by comma, semicolon or tab.
     *
     * @return list<array<string,string>>
     */
    public static function parseText(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', str_replace(["\r\n", "\r"], "\n", $text));
        $lines = array_values(array_filter(explode("\n", $text), static fn ($l) => trim($l) !== ''));
        if (!$lines) {
            return [];
        }
        $counts = ['', ',' => substr_count($lines[0], ','), ';' => substr_count($lines[0], ';'), "\t" => substr_count($lines[0], "\t")];
        unset($counts[0]);
        arsort($counts);
        $delim = (string) array_key_first($counts);
        if ($counts[$delim] === 0) {
            $delim = ',';
        }

        $first = array_map(static fn ($h) => strtolower(trim((string) $h)), str_getcsv($lines[0], $delim, '"', '\\'));
        $first = array_map(static fn ($h) => in_array($h, ['e-mail', 'mail', 'email address', 'e-mail address'], true) ? 'email' : $h, $first);
        $rows = [];
        if (in_array('email', $first, true) && !str_contains($lines[0], '@')) {
            $header = array_map(static fn ($h) => preg_replace('/[^a-z0-9_]+/', '_', $h), $first);
            foreach (array_slice($lines, 1) as $line) {
                $cols = str_getcsv($line, $delim, '"', '\\');
                $cols = array_pad(array_slice($cols, 0, count($header)), count($header), '');
                $rows[] = array_combine($header, array_map(static fn ($v) => trim((string) $v), $cols));
            }
            return $rows;
        }
        foreach ($lines as $line) {
            if (preg_match('/^\s*"?([^"<]*?)"?\s*<([^>]+@[^>]+)>/', $line, $m)) {
                $rows[] = ['email' => trim($m[2]), 'name' => trim($m[1])];
                continue;
            }
            $email = '';
            $name = '';
            foreach (preg_split('/[,;\t]+/', $line) as $f) {
                $f = trim($f, " \"'");
                if ($email === '' && str_contains($f, '@')) {
                    $email = $f;
                } elseif ($name === '' && $f !== '') {
                    $name = $f;
                }
            }
            $rows[] = ['email' => $email, 'name' => $name];
        }
        return $rows;
    }

    /**
     * Drops invalid, duplicate, suppressed and (optionally) role addresses; interleaves by domain.
     *
     * @param list<array<string,string>> $rows
     * @param array<string,true> $suppressed
     * @return array{recipients: list<array<string,string>>, stats: array<string,int>}
     */
    public static function clean(array $rows, array $suppressed = [], bool $skipRoles = true): array
    {
        $stats = ['rows' => count($rows), 'invalid' => 0, 'duplicate' => 0, 'suppressed' => 0, 'role' => 0, 'queued' => 0];
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            $row['email'] = $email;
            if (!PHPMailer::validateAddress($email)) {
                $stats['invalid']++;
            } elseif (isset($seen[$email])) {
                $stats['duplicate']++;
            } elseif (isset($suppressed[$email])) {
                $stats['suppressed']++;
            } elseif ($skipRoles && in_array(strstr($email, '@', true), self::ROLES, true)) {
                $stats['role']++;
            } else {
                $out[] = $row;
            }
            $seen[$email] = true;
        }
        $out = self::interleaveByDomain($out);
        $stats['queued'] = count($out);
        return ['recipients' => $out, 'stats' => $stats];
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

    public static function appendEmails(string $path, array $emails): void
    {
        if ($emails) {
            file_put_contents($path, implode("\n", array_map('strtolower', $emails)) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * Round-robin across recipient domains so no single provider (gmail, outlook...)
     * gets a burst of consecutive messages, which triggers throttling.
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
