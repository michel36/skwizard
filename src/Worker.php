<?php

declare(strict_types=1);

namespace SkWizard;

/** One sending process: claims batches from the Queue and sends them over keep-alive SMTP connections. */
final class Worker
{
    private const MAX_REQUEUES = 5;
    private const SMTP_LEVEL = [Classifier::SMTP, Classifier::AUTH, Classifier::THROTTLE, Classifier::BLOCKED];

    /** @var array<int, SmtpSender> */
    private array $senders = [];
    private array $job;
    private Template $template;
    /** @var resource */
    private $log;

    public function __construct(private readonly string $dir, private readonly int $id)
    {
    }

    public function run(): int
    {
        umask(0077);
        $this->job = Job::load($this->dir);
        $msg = $this->job['message'];
        $this->template = new Template((string) $msg['subject'], (string) $msg['html'], ($msg['text'] ?? '') !== '' ? $msg['text'] : null);
        $log = fopen(SendLog::path($this->dir, $this->id), 'ab');
        if ($log === false) {
            throw new \RuntimeException('Cannot open send log ' . SendLog::path($this->dir, $this->id));
        }
        $this->log = $log;

        while (true) {
            $c = Queue::claim($this->dir, $this->job);
            if ($c['type'] === 'done') {
                break;
            }
            if ($c['type'] === 'wait') {
                usleep((int) ($c['seconds'] * 1_000_000));
                continue;
            }
            Queue::complete($this->dir, $this->job, $c['smtp'], $this->process($c));
        }
        foreach ($this->senders as $s) {
            $s->reset();
        }
        fclose($this->log);
        return 0;
    }

    private function process(array $c): array
    {
        $res = ['sent' => 0, 'bounced' => 0, 'failed' => 0, 'requeue' => [], 'failure' => null, 'reason' => ''];
        $s = $this->job['settings']['sending'];
        $server = $this->job['settings']['smtps'][$c['smtp']] ?? ['label' => 'dry-run', 'host' => 'dry-run'];
        $groups = array_chunk($c['items'], max(1, (int) $s['bcc_per_email']));

        $halted = fn (): bool => Control::stopped($this->dir) || Control::paused($this->dir);
        foreach ($groups as $g => $group) {
            $at = $c['start'] + $g * $c['interval'];
            while (($wait = $at - microtime(true)) > 0 && !$halted()) {
                usleep((int) (min($wait, 0.2) * 1_000_000));
            }
            if ($halted()) {
                $res['requeue'] = array_merge($res['requeue'], ...array_slice($groups, $g));
                break;
            }

            $out = $this->deliver($c['smtp'], $server, $group);
            foreach (['sent', 'bounced', 'failed'] as $k) {
                $res[$k] += $out[$k];
            }
            $res['requeue'] = array_merge($res['requeue'], $out['requeue']);
            if ($out['failure'] !== null) {
                $res['failure'] = $out['failure'];
                $res['reason'] = $out['reason'];
                $rest = array_slice($groups, $g + 1);
                $res['requeue'] = array_merge($res['requeue'], $rest ? array_merge(...$rest) : []);
                break;
            }
        }
        return $res;
    }

    private function deliver(int $idx, array $server, array $group): array
    {
        $out = ['sent' => 0, 'bounced' => 0, 'failed' => 0, 'requeue' => [], 'failure' => null, 'reason' => ''];
        $s = $this->job['settings']['sending'];
        $label = (string) ($server['label'] ?? $server['host']);
        $dry = !empty($this->job['dry_run']);
        $bounces = [];

        for ($attempt = 1; ; $attempt++) {
            $t0 = microtime(true);
            try {
                $sender = $this->senders[$idx] ??= new SmtpSender($this->job['settings'], $server, $this->template, $this->job['id']);
                $r = $sender->send($group, $dry);
                break;
            } catch (SmtpFailure $e) {
                $kind = Classifier::classify($e->smtpCode, $e->getMessage());
                ($this->senders[$idx] ?? null)?->reset();
                if (in_array($kind, self::SMTP_LEVEL, true)) {
                    $out['failure'] = $kind;
                    $out['reason'] = $e->getMessage();
                    $this->requeue($group, $label, $e->getMessage(), $e->smtpCode, $out);
                    return $out;
                }
                if ($kind === Classifier::SOFT && $attempt <= $s['max_retries'] && !Control::stopped($this->dir)) {
                    usleep((int) (($s['retry_base_delay'] * 2 ** ($attempt - 1) + mt_rand(0, 1000) / 1000) * 1_000_000));
                    continue;
                }
                foreach ($group as $row) {
                    $this->write($row['email'], 'failed', $label, $e->smtpCode, $e->getMessage(), $t0);
                    $out['failed']++;
                }
                return $out;
            }
        }

        if ($r['mime'] !== null && !is_file("{$this->dir}/preview.eml")) {
            file_put_contents("{$this->dir}/preview.eml", $r['mime']);
        }
        foreach ($r['accepted'] as $email) {
            $this->write($email, $dry ? 'dry_run' : 'sent', $label, 250, null, $t0);
            $out['sent']++;
        }
        $byEmail = array_column($group, null, 'email');
        foreach ($r['rejected'] as $email => $rej) {
            $kind = Classifier::classify($rej['code'], $rej['reply'], true);
            if ($kind === Classifier::BOUNCE) {
                $this->write($email, 'bounced', $label, $rej['code'], $rej['reply'], $t0);
                $bounces[] = $email;
                $out['bounced']++;
            } elseif ($kind === Classifier::FAILED) {
                $this->write($email, 'failed', $label, $rej['code'], $rej['reply'], $t0);
                $out['failed']++;
            } else {
                if (in_array($kind, self::SMTP_LEVEL, true)) {
                    $out['failure'] = $kind;
                    $out['reason'] = $rej['reply'];
                }
                $this->requeue([$byEmail[$email] ?? ['email' => $email]], $label, $rej['reply'], $rej['code'], $out);
            }
        }
        if ($bounces && !empty($s['suppress_bounces']) && !empty($this->job['suppression_file'])) {
            RecipientList::appendEmails($this->job['suppression_file'], $bounces);
        }
        return $out;
    }

    private function requeue(array $rows, string $label, string $reason, int $code, array &$out): void
    {
        foreach ($rows as $row) {
            $row['_tries'] = ($row['_tries'] ?? 0) + 1;
            if ($row['_tries'] > self::MAX_REQUEUES) {
                unset($row['_tries']);
                $this->write($row['email'], 'failed', $label, $code, 'Gave up after ' . self::MAX_REQUEUES . " tries: {$reason}", microtime(true));
                $out['failed']++;
            } else {
                $this->write($row['email'], 'deferred', $label, $code, $reason, microtime(true));
                $out['requeue'][] = $row;
            }
        }
    }

    private function write(string $email, string $status, string $smtp, int $code, ?string $error, float $t0): void
    {
        $line = json_encode([
            'ts' => date('c'),
            'email' => $email,
            'status' => $status,
            'smtp' => $smtp,
            'code' => $code ?: null,
            'error' => $error !== null ? mb_substr($error, 0, 300) : null,
            'worker' => $this->id,
            'ms' => (int) ((microtime(true) - $t0) * 1000),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        // An unrecorded send would be repeated on Continue, so stop instead.
        if (fwrite($this->log, $line) !== strlen($line) || !fflush($this->log)) {
            throw new \RuntimeException('Cannot write send log (disk full?)');
        }
    }
}
