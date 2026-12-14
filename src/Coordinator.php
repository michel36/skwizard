<?php

declare(strict_types=1);

namespace SkWizard;

/** Runs a job: rebuilds the queue, starts the worker processes and writes status.json until they finish. */
final class Coordinator
{
    private const RECENT = 60;

    private array $offsets = [];
    private array $counts = ['sent' => 0, 'failed' => 0, 'bounced' => 0, 'deferred' => 0];
    private array $perSmtp = [];
    private array $recent = [];
    private array $speed = [];

    public function __construct(private readonly string $dir)
    {
    }

    /** @param (callable(array): void)|null $onTick */
    public function run(?callable $onTick = null): array
    {
        umask(0077);
        $job = Job::load($this->dir);
        $startedAt = time();
        $status = ['id' => $job['id'], 'name' => $job['name'], 'total' => $job['total'], 'started_at' => $startedAt, 'pid' => getmypid(), 'error' => null];

        $done = SendLog::doneEmails($this->dir);
        $in = fopen("{$this->dir}/recipients.jsonl", 'rb');
        $q = fopen("{$this->dir}/queue.jsonl", 'wb');
        $remaining = 0;
        while (($line = fgets($in)) !== false) {
            $row = json_decode($line, true);
            if (is_array($row) && !isset($done[$row['email']])) {
                fwrite($q, $line);
                $remaining++;
            }
        }
        fclose($in);
        fclose($q);
        $startAt = ($job['start_at'] ?? 0) > time() ? (int) $job['start_at'] : null;
        Queue::init($this->dir, $remaining, $startAt);
        $this->collect();

        $threads = min((int) $job['settings']['sending']['threads'], max(1, (int) ceil($remaining / max(1, (int) $job['settings']['sending']['bcc_per_email']))));
        $procs = [];
        if ($remaining > 0) {
            for ($w = 0; $w < $threads; $w++) {
                $procs[$w] = Launcher::spawn([Launcher::php(), Paths::root() . '/bin/worker.php', $this->dir, (string) $w], "{$this->dir}/logs/w{$w}.err");
            }
        }

        $errors = [];
        while (true) {
            foreach ($procs as $w => $p) {
                $ps = proc_get_status($p);
                if (!$ps['running']) {
                    if ($ps['exitcode'] !== 0) {
                        $err = trim((string) @file_get_contents("{$this->dir}/logs/w{$w}.err"));
                        $errors[] = $err !== '' ? substr($err, strrpos("\n" . $err, "\n")) : "Worker {$w} exited with code {$ps['exitcode']}";
                        Control::stop($this->dir, end($errors));
                    }
                    proc_close($p);
                    unset($procs[$w]);
                }
            }
            $this->collect();
            $status = $this->status($job, $status, $procs ? null : $errors);
            JsonFile::write("{$this->dir}/status.json", $status);
            if ($onTick) {
                $onTick($status);
            }
            if (!$procs) {
                return $status;
            }
            usleep(300_000);
        }
    }

    private function status(array $job, array $base, ?array $finalErrors): array
    {
        $st = Queue::read($this->dir);
        $finished = $this->counts['sent'] + $this->counts['failed'] + $this->counts['bounced'];
        $now = microtime(true);
        $this->speed[] = [$now, $finished];
        while (count($this->speed) > 2 && $now - $this->speed[0][0] > 5) {
            array_shift($this->speed);
        }
        $rate = ($now - $this->speed[0][0]) > 0.5 ? ($finished - $this->speed[0][1]) / ($now - $this->speed[0][0]) : 0;

        if ($finalErrors !== null) {
            $state = $finalErrors ? 'error' : (Control::stopped($this->dir) || $finished < $job['total'] ? 'stopped' : 'done');
            $note = $finalErrors ? implode("\n", $finalErrors) : (Control::stopped($this->dir) ? Control::stopReason($this->dir) : '');
        } elseif (Control::stopped($this->dir)) {
            [$state, $note] = ['stopping', 'Finishing messages in progress...'];
        } elseif (Control::paused($this->dir)) {
            [$state, $note] = ['paused', Control::pauseReason($this->dir) ?: 'Paused. Press Continue to resume.'];
        } elseif (($st['note'] ?? '') !== '') {
            [$state, $note] = ['waiting', $st['note']];
        } else {
            [$state, $note] = ['running', ''];
        }

        $smtps = $job['settings']['smtps'];
        $usage = Queue::usageInfo($smtps);
        $smtpRows = [];
        foreach ($smtps as $i => $x) {
            $label = $x['label'];
            $pausedUntil = (float) ($st['smtp'][$i]['paused_until'] ?? 0);
            $smtpRows[] = [
                'label' => $label,
                'sent' => $this->perSmtp[$label]['sent'] ?? 0,
                'failed' => ($this->perSmtp[$label]['failed'] ?? 0) + ($this->perSmtp[$label]['bounced'] ?? 0),
                'deferred' => $this->perSmtp[$label]['deferred'] ?? 0,
                'paused_until' => $pausedUntil > $now ? (int) $pausedUntil : null,
                'reason' => $pausedUntil > $now ? ($st['smtp'][$i]['reason'] ?? '') : '',
            ] + $usage[$i];
        }

        return array_merge($base, [
            'state' => $state,
            'note' => $note,
            'sent' => $this->counts['sent'],
            'failed' => $this->counts['failed'],
            'bounced' => $this->counts['bounced'],
            'remaining' => max(0, $job['total'] - $finished),
            'speed' => round($rate, 1),
            'elapsed' => time() - $base['started_at'],
            'updated_at' => time(),
            'finished_at' => $finalErrors !== null ? time() : null,
            'smtps' => $smtpRows,
            'recent' => array_reverse($this->recent),
        ]);
    }

    private function collect(): void
    {
        clearstatcache();
        foreach (SendLog::files($this->dir) as $file) {
            $off = $this->offsets[$file] ?? 0;
            if (filesize($file) <= $off) {
                continue;
            }
            $fh = fopen($file, 'rb');
            fseek($fh, $off);
            while (($line = fgets($fh)) !== false && str_ends_with($line, "\n")) {
                $off += strlen($line);
                $rec = json_decode($line, true);
                if (!is_array($rec)) {
                    continue;
                }
                $k = $rec['status'] === 'dry_run' ? 'sent' : $rec['status'];
                if (isset($this->counts[$k])) {
                    $this->counts[$k]++;
                    $this->perSmtp[$rec['smtp']][$k] = ($this->perSmtp[$rec['smtp']][$k] ?? 0) + 1;
                }
                $this->recent[] = array_intersect_key($rec, array_flip(['ts', 'email', 'status', 'smtp', 'code', 'error']));
                if (count($this->recent) > self::RECENT) {
                    array_shift($this->recent);
                }
            }
            fclose($fh);
            $this->offsets[$file] = $off;
        }
    }
}
