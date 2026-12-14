#!/usr/bin/env php
<?php

declare(strict_types=1);

use SkWizard\Config;
use SkWizard\RecipientList;
use SkWizard\Template;
use SkWizard\WorkerPool;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['list:', 'template:', 'campaign:', 'campaign-dir:', 'config:', 'workers:', 'rate:', 'subject:', 'dry-run', 'yes', 'help']);
if (isset($opts['help']) || (empty($opts['campaign-dir']) && (empty($opts['list']) || empty($opts['template'])))) {
    fwrite(STDERR, <<<TXT
Usage: php bin/send.php --list=lists/file.csv --template=templates/welcome [options]
       php bin/send.php --campaign-dir=storage/campaigns/<id>   (used by the web panel)

  --campaign=NAME   Campaign id (used for logs + resume). Default: <template>-<date>
  --workers=N       Parallel processes (overrides config)
  --rate=N          Messages/second per worker, 0 = unlimited (overrides config)
  --subject=TEXT    Override template subject
  --config=PATH     Config file (default config/config.php)
  --dry-run         Build every message but do not send; writes logs/preview-<campaign>.eml
  --yes             Do not ask for confirmation

Re-running with the same --campaign skips recipients already sent.

TXT);
    exit(isset($opts['help']) ? 0 : 1);
}

$root = dirname(__DIR__);
$campaignDir = isset($opts['campaign-dir']) ? rtrim($opts['campaign-dir'], '/') : null;
$status = [];
$writeStatus = static function (array $patch) use (&$status, $campaignDir): void {
    if ($campaignDir === null) {
        return;
    }
    $status = array_merge($status, $patch, ['updated_at' => time()]);
    $tmp = "{$campaignDir}/status.json.tmp";
    file_put_contents($tmp, json_encode($status, JSON_PRETTY_PRINT));
    rename($tmp, "{$campaignDir}/status.json");
};

try {
    $cfg = Config::load($opts['config'] ?? "{$root}/config/config.php");

    if ($campaignDir !== null) {
        $meta = json_decode((string) @file_get_contents("{$campaignDir}/meta.json"), true);
        if (!is_array($meta)) {
            throw new \RuntimeException("Invalid campaign dir: {$campaignDir}");
        }
        $opts['list'] = "{$campaignDir}/list.csv";
        $opts['template'] = "{$campaignDir}/template";
        $opts['campaign'] = $meta['id'];
        $opts['workers'] ??= $meta['workers'] ?? null;
        $opts['rate'] ??= $meta['rate'] ?? null;
        $opts['yes'] = false;
        if (!empty($meta['dry_run'])) {
            $opts['dry-run'] = false;
        }
        $logDir = "{$campaignDir}/logs";
        $writeStatus(['state' => 'running', 'pid' => getmypid(), 'started_at' => time(), 'finished_at' => null, 'error' => null]);
    } else {
        $logDir = "{$root}/logs";
    }
    if (!is_dir($logDir)) {
        mkdir($logDir, 0775, true);
    }

    if (isset($opts['workers'])) {
        $cfg['sending']['workers'] = max(1, (int) $opts['workers']);
    }
    if (isset($opts['rate'])) {
        $cfg['sending']['rate_per_worker'] = max(0, (float) $opts['rate']);
    }

    $template = Template::fromDir($opts['template']);
    if (isset($opts['subject'])) {
        $template = new Template($opts['subject'], $template->html, $template->text);
    }

    $campaign = $opts['campaign'] ?? basename(rtrim($opts['template'], '/')) . '-' . date('Ymd');
    $campaign = preg_replace('/[^A-Za-z0-9_.-]/', '-', $campaign);
    $dryRun = isset($opts['dry-run']);

    $suppressed = RecipientList::loadEmailSet($cfg['suppression_file'] ?? null);
    $alreadySent = WorkerPool::sentEmails($logDir, $campaign);
    ['recipients' => $recipients, 'stats' => $stats] = RecipientList::load($opts['list'], $suppressed, $alreadySent);

    $s = $cfg['sending'];
    printf(
        "Campaign: %s%s\nRows: %d | invalid: %d | duplicate: %d | suppressed: %d | already sent: %d | to send: %d\n"
        . "Workers: %d | rate/worker: %s msg/s | SMTP servers: %d\n",
        $campaign,
        $dryRun ? ' (DRY RUN)' : '',
        $stats['rows'], $stats['invalid'], $stats['duplicate'], $stats['suppressed'], $stats['already_sent'], $stats['queued'],
        $s['workers'],
        $s['rate_per_worker'] > 0 ? $s['rate_per_worker'] : 'unlimited',
        count($cfg['smtp'])
    );
    $writeStatus(['stats' => $stats, 'total' => $stats['queued'], 'sent' => 0, 'failed' => 0, 'dry_run' => $dryRun]);

    if (!$recipients) {
        echo "Nothing to send.\n";
        $writeStatus(['state' => 'done', 'finished_at' => time()]);
        exit(0);
    }
    if (!$dryRun && !isset($opts['yes'])) {
        echo 'Send now? [y/N] ';
        if (strtolower(trim((string) fgets(STDIN))) !== 'y') {
            echo "Aborted.\n";
            exit(1);
        }
    }

    $lastWrite = 0.0;
    $onProgress = static function (array $c, int $total) use (&$lastWrite, $writeStatus): void {
        if (microtime(true) - $lastWrite >= 0.5) {
            $lastWrite = microtime(true);
            $writeStatus(['sent' => $c['sent'], 'failed' => $c['failed']]);
        }
    };

    $pool = new WorkerPool($cfg, $template, $campaign, $logDir, $dryRun);
    $r = $pool->run($recipients, (int) $s['workers'], $onProgress);

    if ($r['worker_errors'] > 0) {
        throw new \RuntimeException(sprintf(
            '%d worker(s) failed after %d ok, %d failed (see errors above). Fix the cause and re-run to resume.',
            $r['worker_errors'], $r['sent'], $r['failed']
        ));
    }
    $done = $r['sent'] + $r['failed'];
    $writeStatus([
        'state' => $done < count($recipients) ? 'stopped' : 'done',
        'sent' => $r['sent'],
        'failed' => $r['failed'],
        'finished_at' => time(),
        'elapsed' => round($r['elapsed'], 2),
    ]);
    printf(
        "Done: %d ok, %d failed in %.1fs (%.1f msg/s). Logs: %s/%s.w*.jsonl\n",
        $r['sent'], $r['failed'], $r['elapsed'], $done / max(0.001, $r['elapsed']), $logDir, $campaign
    );
    if ($dryRun) {
        echo 'Preview: ' . WorkerPool::previewPath($logDir, $campaign) . "\n";
    }
    exit($done < count($recipients) ? 3 : ($r['failed'] > 0 ? 2 : 0));
} catch (\Throwable $e) {
    $writeStatus(['state' => 'error', 'error' => $e->getMessage(), 'finished_at' => time()]);
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
