<?php

declare(strict_types=1);

namespace SkWizard;

/**
 * Shared work queue for all worker processes of a job (state.json under flock).
 * Decides which SMTP each batch goes through and when: rotation every N emails,
 * per-SMTP rate and daily caps (incl. warm-up), batch pauses, scheduled start,
 * SMTP auto-pause on throttling/blocking, and requeueing.
 */
final class Queue
{
    private const CHUNK = 10;
    private const USAGE_DAYS = 14;

    public static function init(string $dir, int $remaining, ?int $startAt): void
    {
        JsonFile::write("{$dir}/state.json", [
            'cursor' => 0, 'remaining' => $remaining, 'requeue' => [], 'inflight' => 0,
            'start_at' => $startAt, 'resume_at' => 0, 'batch_count' => 0,
            'rot_count' => 0, 'rot_pos' => 0, 'rr' => 0,
            'smtp' => [], 'note' => '', 'sent' => 0, 'bounced' => 0,
        ]);
    }

    public static function read(string $dir): array
    {
        return JsonFile::read("{$dir}/state.json");
    }

    /** @return array{type:'done'}|array{type:'wait', seconds:float}|array{type:'work', smtp:int, items:list<array>, start:float, interval:float} */
    public static function claim(string $dir, array $job): array
    {
        if (Control::stopped($dir)) {
            return ['type' => 'done'];
        }
        if (Control::paused($dir)) {
            return ['type' => 'wait', 'seconds' => 0.5];
        }
        return JsonFile::update("{$dir}/state.json", static function (array &$st) use ($dir, $job): array {
            $now = microtime(true);
            $s = $job['settings']['sending'];
            $wait = static function (float $sec, string $note) use (&$st): array {
                $st['note'] = $note;
                return ['type' => 'wait', 'seconds' => max(0.2, min(1.0, $sec))];
            };
            if (($st['start_at'] ?? 0) > $now) {
                return $wait($st['start_at'] - $now, 'Scheduled to start at ' . date('Y-m-d H:i', (int) $st['start_at']));
            }
            if ($st['resume_at'] > $now) {
                return $wait($st['resume_at'] - $now, 'Batch pause, continuing at ' . date('H:i:s', (int) ceil($st['resume_at'])));
            }
            if (!$st['requeue'] && $st['remaining'] <= 0) {
                $st['note'] = '';
                return $st['inflight'] > 0 ? ['type' => 'wait', 'seconds' => 0.3] : ['type' => 'done'];
            }

            return JsonFile::update(Paths::data() . '/usage.json', static function (array &$usage) use (&$st, $dir, $job, $s, $now, $wait): array {
                $smtps = $job['settings']['smtps'] ?: [['id' => 'dry-run', 'label' => 'dry-run', 'per_second' => 0, 'daily_limit' => 0, 'warmup' => false]];
                $n = count($smtps);
                $today = date('Y-m-d');
                $left = [];
                $avail = [];
                $minPause = INF;
                foreach ($smtps as $i => $x) {
                    $cap = self::capToday($x, $usage, $today);
                    $left[$i] = $cap === null ? PHP_INT_MAX : max(0, $cap - ($usage[$x['id']]['days'][$today] ?? 0));
                    $pausedUntil = $st['smtp'][$i]['paused_until'] ?? 0;
                    if ($pausedUntil > $now && $left[$i] > 0) {
                        $minPause = min($minPause, $pausedUntil);
                    }
                    $avail[$i] = $left[$i] > 0 && $pausedUntil <= $now;
                }
                if (!in_array(true, $avail, true)) {
                    return $minPause < INF
                        ? $wait($minPause - $now, 'All SMTPs are paused (auto-protection) until ' . date('H:i:s', (int) $minPause))
                        : $wait(5, 'All SMTPs reached their daily limit. Sending continues tomorrow.');
                }

                $chunk = self::CHUNK;
                if ($s['rotate_every'] > 0) {
                    $pos = $st['rot_pos'] % $n;
                    if (!$avail[$pos]) {
                        for ($k = 1; $k <= $n && !$avail[($pos + $k) % $n]; $k++);
                        $pos = ($pos + $k) % $n;
                        $st['rot_count'] = 0;
                    }
                    $chunk = min($chunk, $s['rotate_every'] - $st['rot_count']);
                } else {
                    for ($k = 0; $k < $n && !$avail[($st['rr'] + $k) % $n]; $k++);
                    $pos = ($st['rr'] + $k) % $n;
                    $st['rr'] = $pos + 1;
                }
                if ($s['batch_size'] > 0) {
                    $chunk = min($chunk, $s['batch_size'] - $st['batch_count']);
                }
                $bcc = max(1, (int) $s['bcc_per_email']);
                $need = (int) min($chunk * $bcc, $left[$pos]);

                $items = array_splice($st['requeue'], 0, $need);
                if (count($items) < $need && $st['remaining'] > 0) {
                    $fh = fopen("{$dir}/queue.jsonl", 'rb');
                    fseek($fh, $st['cursor']);
                    while (count($items) < $need && ($line = fgets($fh)) !== false) {
                        $st['remaining']--;
                        $row = json_decode($line, true);
                        if (is_array($row)) {
                            $items[] = $row;
                        }
                    }
                    $st['cursor'] = ftell($fh);
                    fclose($fh);
                }
                if (!$items) {
                    return ['type' => 'wait', 'seconds' => 0.3];
                }

                $units = (int) ceil(count($items) / $bcc);
                $rate = (float) ($smtps[$pos]['per_second'] ?? 0);
                $interval = $rate > 0 ? 1 / $rate : 0.0;
                $start = max($now, (float) ($st['smtp'][$pos]['next_free'] ?? 0));
                $st['smtp'][$pos]['next_free'] = $start + $units * $interval;

                $st['rot_count'] += $units;
                if ($s['rotate_every'] > 0 && $st['rot_count'] >= $s['rotate_every']) {
                    $st['rot_pos'] = ($pos + 1) % $n;
                    $st['rot_count'] = 0;
                } else {
                    $st['rot_pos'] = $pos;
                }
                if ($s['batch_size'] > 0) {
                    $st['batch_count'] += $units;
                    if ($st['batch_count'] >= $s['batch_size']) {
                        $st['batch_count'] = 0;
                        $st['resume_at'] = $start + $units * $interval + $s['batch_pause'];
                    }
                }
                $id = $smtps[$pos]['id'];
                if (empty($job['dry_run'])) {
                    $usage[$id]['first_day'] ??= $today;
                    $usage[$id]['days'][$today] = ($usage[$id]['days'][$today] ?? 0) + count($items);
                    $usage[$id]['days'] = array_slice($usage[$id]['days'], -self::USAGE_DAYS, null, true);
                }
                $st['inflight']++;
                $st['note'] = '';
                return ['type' => 'work', 'smtp' => $pos, 'items' => $items, 'start' => $start, 'interval' => $interval];
            });
        });
    }

    /**
     * @param array{sent:int, bounced:int, failed:int, requeue:list<array>, failure:?string, reason:string} $r
     */
    public static function complete(string $dir, array $job, int $smtp, array $r): void
    {
        JsonFile::update("{$dir}/state.json", static function (array &$st) use ($dir, $job, $smtp, $r): void {
            $now = microtime(true);
            $s = $job['settings']['sending'];
            $st['inflight'] = max(0, $st['inflight'] - 1);
            if ($r['requeue']) {
                $st['requeue'] = array_merge($r['requeue'], $st['requeue']);
            }
            if ($r['requeue'] && empty($job['dry_run'])) {
                $id = $job['settings']['smtps'][$smtp]['id'] ?? 'dry-run';
                JsonFile::update(Paths::data() . '/usage.json', static function (array &$u) use ($id, $r): void {
                    $today = date('Y-m-d');
                    $u[$id]['days'][$today] = max(0, ($u[$id]['days'][$today] ?? 0) - count($r['requeue']));
                });
            }
            $m = ($st['smtp'][$smtp] ?? []) + ['paused_until' => 0, 'reason' => '', 'fails' => 0, 'next_free' => 0];
            if ($r['failure'] !== null) {
                $m['fails']++;
                $m['paused_until'] = $now + Classifier::pauseSeconds($r['failure'], $m['fails'], $s);
                $m['reason'] = mb_substr($r['failure'] . ': ' . $r['reason'], 0, 300);
                $m['next_free'] = 0;
            } elseif ($r['sent'] > 0) {
                $m['fails'] = 0;
            }
            $st['smtp'][$smtp] = $m;
            $st['sent'] += $r['sent'];
            $st['bounced'] += $r['bounced'];

            $seen = $st['sent'] + $st['bounced'];
            if (!empty($s['bounce_guard']) && empty($st['bounce_guard_tripped']) && $st['bounced'] >= 20 && $st['bounced'] / $seen > 0.10) {
                $st['bounce_guard_tripped'] = true;
                Control::pause($dir, sprintf(
                    'Paused: %.0f%% of recipients bounced. High bounce rates get SMTPs blacklisted - clean your list, then press Continue.',
                    100 * $st['bounced'] / $seen
                ));
            }
        });
    }

    /** Recipients this SMTP may still receive today (null = unlimited). */
    public static function capToday(array $smtp, array $usage, string $today): ?int
    {
        $cap = ($smtp['daily_limit'] ?? 0) > 0 ? (int) $smtp['daily_limit'] : null;
        if (!empty($smtp['warmup'])) {
            $first = $usage[$smtp['id']]['first_day'] ?? $today;
            $days = max(0, (int) ((strtotime($today) - strtotime($first)) / 86400));
            $w = (int) floor($smtp['warmup_start'] * (1 + $smtp['warmup_increase'] / 100) ** $days);
            $cap = $cap === null ? $w : min($cap, $w);
        }
        return $cap;
    }

    /** @return list<array{used_today:int, cap_today:?int}> */
    public static function usageInfo(array $smtps): array
    {
        $usage = JsonFile::read(Paths::data() . '/usage.json');
        $today = date('Y-m-d');
        return array_map(static fn ($x) => [
            'used_today' => (int) ($usage[$x['id']]['days'][$today] ?? 0),
            'cap_today' => self::capToday($x, $usage, $today),
        ], $smtps);
    }
}
