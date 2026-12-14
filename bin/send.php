#!/usr/bin/env php
<?php

declare(strict_types=1);

// Command-line sending with the same engine and settings as the desktop app.

use SkWizard\Control;
use SkWizard\Coordinator;
use SkWizard\Job;
use SkWizard\RecipientList;
use SkWizard\Settings;
use SkWizard\Template;

require dirname(__DIR__) . '/vendor/autoload.php';

$opts = getopt('', ['list:', 'template:', 'resume:', 'threads:', 'subject:', 'dry-run', 'help']);
if (isset($opts['help']) || (!isset($opts['resume']) && (empty($opts['list']) || empty($opts['template'])))) {
    fwrite(STDERR, <<<TXT
Usage: php bin/send.php --list=lists/file.csv --template=templates/welcome [--threads=N] [--subject=TEXT] [--dry-run]
       php bin/send.php --resume=<job id>

Uses the SMTP servers and sending options saved in the desktop app (settings.json in the data folder).
Exit codes: 0 done, 1 error, 2 some recipients failed, 3 stopped before finishing.

TXT);
    exit(isset($opts['help']) ? 0 : 1);
}

try {
    if (isset($opts['resume'])) {
        $dir = Job::dir($opts['resume']);
        if (Job::isActive(Job::status($dir))) {
            throw new \RuntimeException('This job is still running. Pause/continue it in the app instead.');
        }
    } else {
        $s = Settings::load();
        if (isset($opts['threads'])) {
            $s['sending']['threads'] = max(1, (int) $opts['threads']);
        }
        $tpl = Template::fromDir($opts['template']);
        $c = RecipientList::clean(
            RecipientList::fromFile($opts['list']),
            RecipientList::loadEmailSet(Settings::suppressionFile()),
            $s['sending']['skip_roles']
        );
        echo 'Recipients: ' . json_encode($c['stats']) . "\n";
        $dir = Job::create($s, ['subject' => $opts['subject'] ?? $tpl->subject, 'html' => $tpl->html, 'text' => $tpl->text ?? ''], $c['recipients'], $c['stats'], null, isset($opts['dry-run']));
    }
    echo "Job: {$dir}\n";
    Control::clear($dir);
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        $stop = static function () use ($dir): void {
            fwrite(STDERR, "\nStopping (finishing messages in progress)...\n");
            Control::stop($dir, 'Stopped from the command line');
        };
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);
    }
    $st = (new Coordinator($dir))->run(static function (array $st): void {
        fprintf(STDERR, "\r[%s] %d/%d sent=%d failed=%d bounced=%d %.1f msg/s %s   ",
            $st['state'], $st['total'] - $st['remaining'], $st['total'], $st['sent'], $st['failed'], $st['bounced'], $st['speed'], $st['note']);
    });
    fwrite(STDERR, "\n");
    if (is_file("{$dir}/preview.eml")) {
        echo "Preview: {$dir}/preview.eml\n";
    }
    echo "Finished: {$st['state']} {$st['note']}\n";
    exit(match ($st['state']) { 'error' => 1, 'stopped' => 3, default => ($st['failed'] + $st['bounced'] > 0 ? 2 : 0) });
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
