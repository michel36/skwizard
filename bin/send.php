#!/usr/bin/env php
<?php

declare(strict_types=1);

use SkWizard\Config;
use SkWizard\RecipientList;
use SkWizard\Template;
use SkWizard\WorkerPool;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['list:', 'template:', 'campaign:', 'config:', 'workers:', 'rate:', 'subject:', 'dry-run', 'yes', 'help']);
if (isset($opts['help']) || empty($opts['list']) || empty($opts['template'])) {
    fwrite(STDERR, <<<TXT
Usage: php bin/send.php --list=lists/file.csv --template=templates/welcome [options]

  --campaign=NAME   Campaign id (used for logs + resume). Default: <template>-<date>
  --workers=N       Parallel processes (overrides config)
  --rate=N          Messages/second per worker, 0 = unlimited (overrides config)
  --subject=TEXT    Override template subject
  --config=PATH     Config file (default config/config.php)
  --dry-run         Build every message but do not send; writes var/preview-<campaign>.eml
  --yes             Do not ask for confirmation

Re-running with the same --campaign skips recipients already sent.

TXT);
    exit(isset($opts['help']) ? 0 : 1);
}

$root = dirname(__DIR__);
try {
    $cfg = Config::load($opts['config'] ?? "{$root}/config/config.php");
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
    $logDir = "{$root}/logs";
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

    if (!$recipients) {
        echo "Nothing to send.\n";
        exit(0);
    }
    if (!$dryRun && !isset($opts['yes'])) {
        echo 'Send now? [y/N] ';
        if (strtolower(trim((string) fgets(STDIN))) !== 'y') {
            echo "Aborted.\n";
            exit(1);
        }
    }

    $pool = new WorkerPool($cfg, $template, $campaign, $logDir, $dryRun);
    $r = $pool->run($recipients, (int) $s['workers']);

    printf(
        "Done: %d ok, %d failed in %.1fs (%.1f msg/s). Logs: logs/%s.w*.jsonl\n",
        $r['sent'], $r['failed'], $r['elapsed'], ($r['sent'] + $r['failed']) / max(0.001, $r['elapsed']), $campaign
    );
    if ($dryRun) {
        echo "Preview: var/preview-{$campaign}.eml\n";
    }
    exit($r['failed'] > 0 ? 2 : 0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
