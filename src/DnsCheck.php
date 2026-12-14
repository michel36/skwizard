<?php

declare(strict_types=1);

namespace SkWizard;

/** Checks the DNS records that decide inbox vs. spam: SPF, DKIM, DMARC, MX, rDNS. */
final class DnsCheck
{
    /** @return list<array{ok:bool, label:string, detail:string}> */
    public static function run(string $domain, string $selector = 'mail', ?string $ip = null): array
    {
        $out = [];
        $add = static function (bool $ok, string $label, string $detail) use (&$out): void {
            $out[] = ['ok' => $ok, 'label' => $label, 'detail' => $detail];
        };

        $spf = array_values(array_filter(self::txt($domain), static fn ($t) => stripos($t, 'v=spf1') === 0));
        $add(count($spf) === 1, 'SPF', $spf ? implode(' | ', $spf) . (count($spf) > 1 ? '  (multiple SPF records = permerror)' : '') : "missing TXT \"v=spf1 ...\" on {$domain}");
        if (count($spf) === 1 && preg_match('/[+?]all\b/', $spf[0])) {
            $add(false, 'SPF', 'ends with +all/?all, use ~all or -all');
        }

        $dkim = array_values(array_filter(self::txt("{$selector}._domainkey.{$domain}"), static fn ($t) => stripos($t, 'p=') !== false));
        $add((bool) $dkim, 'DKIM', $dkim ? "{$selector}._domainkey present" : "missing TXT on {$selector}._domainkey.{$domain}");

        $dmarc = array_values(array_filter(self::txt("_dmarc.{$domain}"), static fn ($t) => stripos($t, 'v=DMARC1') === 0));
        $add((bool) $dmarc, 'DMARC', $dmarc ? $dmarc[0] : "missing TXT on _dmarc.{$domain} (e.g. \"v=DMARC1; p=none; rua=mailto:dmarc@{$domain}\")");

        $mx = @dns_get_record($domain, DNS_MX) ?: [];
        $add((bool) $mx, 'MX', $mx ? implode(', ', array_map(static fn ($r) => "{$r['pri']} {$r['target']}", $mx)) : 'no MX (bounces/replies cannot be received)');

        if ($ip !== null && $ip !== '') {
            $ptr = gethostbyaddr($ip);
            $hasPtr = $ptr !== false && $ptr !== $ip;
            $fcrdns = $hasPtr && in_array($ip, gethostbynamel($ptr) ?: [], true);
            $add($fcrdns, 'rDNS', $hasPtr ? "{$ip} -> {$ptr}" . ($fcrdns ? ' -> matches' : ' (forward lookup does not match)') : "no PTR for {$ip}; ask your VPS host to set it to your mail hostname");
        }

        return $out;
    }

    /** @return list<string> */
    private static function txt(string $name): array
    {
        $out = [];
        foreach (@dns_get_record($name, DNS_TXT) ?: [] as $r) {
            $out[] = implode('', $r['entries'] ?? [$r['txt'] ?? '']);
        }
        return $out;
    }
}
