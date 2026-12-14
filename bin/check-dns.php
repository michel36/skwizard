#!/usr/bin/env php
<?php

declare(strict_types=1);

// Checks the DNS records that decide inbox vs. spam: SPF, DKIM, DMARC, MX, rDNS.
// Usage: php bin/check-dns.php example.com [--selector=mail] [--ip=1.2.3.4]

$opts = [];
$positional = [];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--(selector|ip)=(.+)$/', $arg, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        $positional[] = $arg;
    }
}
$domain = $positional[0] ?? null;
if ($domain === null) {
    fwrite(STDERR, "Usage: php bin/check-dns.php example.com [--selector=mail] [--ip=SERVER_IP]\n");
    exit(1);
}
$selector = $opts['selector'] ?? 'mail';
$problems = 0;

$txt = static function (string $name): array {
    $out = [];
    foreach (@dns_get_record($name, DNS_TXT) ?: [] as $r) {
        $out[] = implode('', $r['entries'] ?? [$r['txt'] ?? '']);
    }
    return $out;
};
$report = static function (bool $ok, string $label, string $detail) use (&$problems): void {
    if (!$ok) {
        $problems++;
    }
    printf("%-6s %-7s %s\n", $ok ? '[OK]' : '[FAIL]', $label, $detail);
};

$spf = array_values(array_filter($txt($domain), static fn ($t) => stripos($t, 'v=spf1') === 0));
$report(count($spf) === 1, 'SPF', $spf ? implode(' | ', $spf) . (count($spf) > 1 ? '  (multiple SPF records = permerror)' : '') : "missing TXT \"v=spf1 ...\" on {$domain}");
if (count($spf) === 1 && preg_match('/[+?]all\b/', $spf[0])) {
    $report(false, 'SPF', 'ends with +all/?all, use ~all or -all');
}

$dkim = array_values(array_filter($txt("{$selector}._domainkey.{$domain}"), static fn ($t) => stripos($t, 'p=') !== false));
$report((bool) $dkim, 'DKIM', $dkim ? "{$selector}._domainkey present" : "missing TXT on {$selector}._domainkey.{$domain} (run bin/dkim-keygen.php)");

$dmarc = array_values(array_filter($txt("_dmarc.{$domain}"), static fn ($t) => stripos($t, 'v=DMARC1') === 0));
$report((bool) $dmarc, 'DMARC', $dmarc ? $dmarc[0] : "missing TXT on _dmarc.{$domain} (e.g. \"v=DMARC1; p=none; rua=mailto:dmarc@{$domain}\")");

$mx = @dns_get_record($domain, DNS_MX) ?: [];
$report((bool) $mx, 'MX', $mx ? implode(', ', array_map(static fn ($r) => "{$r['pri']} {$r['target']}", $mx)) : 'no MX (bounces/replies cannot be received)');

if (!empty($opts['ip'])) {
    $ip = $opts['ip'];
    $ptr = gethostbyaddr($ip);
    $hasPtr = $ptr !== false && $ptr !== $ip;
    $fcrdns = $hasPtr && in_array($ip, gethostbynamel($ptr) ?: [], true);
    $report($fcrdns, 'rDNS', $hasPtr ? "{$ip} -> {$ptr}" . ($fcrdns ? ' -> matches' : ' (forward lookup does not match)') : "no PTR for {$ip}; ask your VPS host to set it to your mail hostname");
}

echo $problems ? "\n{$problems} problem(s) found.\n" : "\nAll checks passed.\n";
exit($problems ? 1 : 0);
