<?php

declare(strict_types=1);

namespace SkWizard;

use PHPMailer\PHPMailer\Exception as MailerException;

/**
 * Forks N worker processes. Each worker holds its own keep-alive SMTP connection,
 * sends its share of the list with per-worker throttling and retry/backoff,
 * and appends results to logs/<campaign>.w<N>.jsonl (used for resume).
 */
final class WorkerPool
{
    private bool $stop = false;

    public function __construct(
        private readonly array $cfg,
        private readonly Template $template,
        private readonly string $campaign,
        private readonly string $logDir,
        private readonly bool $dryRun = false,
    ) {
    }

    /**
     * @param (callable(array{sent:int, failed:int}, int): void)|null $onProgress called ~10x/s in the parent
     * @return array{sent:int, failed:int, elapsed:float, worker_errors:int}
     */
    public function run(array $recipients, int $workers, ?callable $onProgress = null): array
    {
        $total = count($recipients);
        $workers = max(1, min($workers, $total));
        $chunks = array_fill(0, $workers, []);
        foreach ($recipients as $i => $r) {
            $chunks[$i % $workers][] = $r;
        }

        $start = microtime(true);
        $logFiles = [];
        for ($w = 0; $w < $workers; $w++) {
            $logFiles[$w] = $this->logPath($w);
        }
        $offsets = array_map(static fn ($f) => is_file($f) ? filesize($f) : 0, $logFiles);
        $counts = ['sent' => 0, 'failed' => 0];

        if ($workers === 1 || !function_exists('pcntl_fork')) {
            $workerErrors = 0;
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
                $handler = function (): void {
                    fwrite(STDERR, "\nStopping (finishing in-flight message)...\n");
                    $this->stop = true;
                };
                pcntl_signal(SIGINT, $handler);
                pcntl_signal(SIGTERM, $handler);
            }
            foreach ($chunks as $w => $chunk) {
                $workerErrors += $this->worker($w, $chunk) === 0 ? 0 : 1;
            }
            $this->collect($logFiles, $offsets, $counts);
            return $counts + ['elapsed' => microtime(true) - $start, 'worker_errors' => $workerErrors];
        }

        $pids = [];
        for ($w = 0; $w < $workers; $w++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new \RuntimeException('pcntl_fork failed');
            }
            if ($pid === 0) {
                pcntl_async_signals(true);
                $handler = function (): void { $this->stop = true; };
                pcntl_signal(SIGINT, $handler);
                pcntl_signal(SIGTERM, $handler);
                exit($this->worker($w, $chunks[$w]));
            }
            $pids[$pid] = $w;
        }

        pcntl_async_signals(true);
        $forward = static function () use (&$pids): void {
            fwrite(STDERR, "\nStopping workers (finishing in-flight messages)...\n");
            foreach (array_keys($pids) as $pid) {
                posix_kill($pid, SIGTERM);
            }
        };
        pcntl_signal(SIGINT, $forward);
        pcntl_signal(SIGTERM, $forward);

        $workerErrors = 0;
        while ($pids) {
            while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
                unset($pids[$pid]);
                if (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                    $workerErrors++;
                }
            }
            $this->collect($logFiles, $offsets, $counts);
            $this->progress($counts, $total, $start);
            if ($onProgress) {
                $onProgress($counts, $total);
            }
            if ($pids) {
                usleep(100_000);
            }
        }
        $this->collect($logFiles, $offsets, $counts);
        $this->progress($counts, $total, $start);
        fwrite(STDERR, "\n");

        return $counts + ['elapsed' => microtime(true) - $start, 'worker_errors' => $workerErrors];
    }

    private function worker(int $id, array $rows): int
    {
        try {
            return $this->work($id, $rows);
        } catch (\Throwable $e) {
            fwrite(STDERR, "\nWorker {$id} failed: {$e->getMessage()}\n");
            return 1;
        }
    }

    private function work(int $id, array $rows): int
    {
        $servers = array_values($this->cfg['smtp']);
        $server = $servers[$id % count($servers)];
        $s = $this->cfg['sending'];
        $interval = $s['rate_per_worker'] > 0 ? 1.0 / $s['rate_per_worker'] : 0.0;
        // Logs and previews contain recipient data: owner-only.
        umask(0077);
        $log = fopen($this->logPath($id), 'ab');
        if ($log === false) {
            throw new \RuntimeException('Cannot open send log ' . $this->logPath($id));
        }
        $preview = $this->dryRun ? self::previewPath($this->logDir, $this->campaign) : null;

        $sender = new SmtpSender($this->cfg, $server, $this->template, $this->campaign);
        $next = microtime(true);

        foreach ($rows as $row) {
            if ($this->stop) {
                break;
            }
            if ($interval > 0) {
                $wait = $next - microtime(true);
                if ($wait > 0) {
                    usleep((int) ($wait * 1_000_000));
                }
                $next = max($next + $interval, microtime(true));
                if ($this->stop) {
                    break;
                }
            }

            $t0 = microtime(true);
            $attempt = 0;
            $error = null;
            $code = 0;
            while (true) {
                $attempt++;
                try {
                    $mime = $sender->send($row, $this->dryRun);
                    if ($preview !== null && $id === 0 && !is_file($preview)) {
                        file_put_contents($preview, $mime);
                    }
                    $error = null;
                    $code = 0;
                    break;
                } catch (MailerException | \RuntimeException $e) {
                    $error = $e->getMessage();
                    $code = $sender->lastSmtpCode();
                    $sender->reset();
                    $permanent = $code >= 500 && $code < 600;
                    if ($permanent || $attempt > $s['max_retries'] || $this->stop) {
                        break;
                    }
                    $delay = $s['retry_base_delay'] * (2 ** ($attempt - 1));
                    usleep((int) (($delay + mt_rand(0, 1000) / 1000) * 1_000_000));
                    if ($this->stop) {
                        break;
                    }
                }
            }

            $line = json_encode([
                'ts' => date('c'),
                'email' => $row['email'],
                'status' => $error === null ? ($this->dryRun ? 'dry_run' : 'sent') : 'failed',
                'attempts' => $attempt,
                'smtp_code' => $code ?: null,
                'error' => $error,
                'worker' => $id,
                'server' => $server['host'],
                'ms' => (int) ((microtime(true) - $t0) * 1000),
            ], JSON_UNESCAPED_SLASHES) . "\n";
            // An unrecorded send would be repeated on resume, so stop instead.
            if (fwrite($log, $line) !== strlen($line) || !fflush($log)) {
                throw new \RuntimeException('Cannot write send log ' . $this->logPath($id) . ' (disk full?)');
            }
        }

        $sender->reset();
        fclose($log);
        return 0;
    }

    private function collect(array $files, array &$offsets, array &$counts): void
    {
        clearstatcache();
        foreach ($files as $w => $file) {
            if (!is_file($file) || filesize($file) <= $offsets[$w]) {
                continue;
            }
            $fh = fopen($file, 'rb');
            fseek($fh, $offsets[$w]);
            while (($line = fgets($fh)) !== false) {
                if (!str_ends_with($line, "\n")) {
                    break;
                }
                $offsets[$w] += strlen($line);
                $rec = json_decode($line, true);
                $counts[($rec['status'] ?? '') === 'failed' ? 'failed' : 'sent']++;
            }
            fclose($fh);
        }
    }

    private function progress(array $c, int $total, float $start): void
    {
        $done = $c['sent'] + $c['failed'];
        $elapsed = max(0.001, microtime(true) - $start);
        fprintf(
            STDERR,
            "\r[%s] %d/%d  ok=%d  failed=%d  %.1f msg/s   ",
            $this->campaign,
            $done,
            $total,
            $c['sent'],
            $c['failed'],
            $done / $elapsed
        );
    }

    public static function previewPath(string $logDir, string $campaign): string
    {
        return "{$logDir}/preview-{$campaign}.eml";
    }

    private function logPath(int $worker): string
    {
        return "{$this->logDir}/{$this->campaign}.w{$worker}.jsonl";
    }

    /** @return array<string,true> emails already sent in a previous run of this campaign */
    public static function sentEmails(string $logDir, string $campaign): array
    {
        $sent = [];
        $prefix = "{$campaign}.w";
        foreach (is_dir($logDir) ? scandir($logDir) : [] as $name) {
            if (!str_starts_with($name, $prefix) || !str_ends_with($name, '.jsonl')) {
                continue;
            }
            $file = "{$logDir}/{$name}";
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $rec = json_decode($line, true);
                if (($rec['status'] ?? '') === 'sent') {
                    $sent[$rec['email']] = true;
                }
            }
        }
        return $sent;
    }
}
