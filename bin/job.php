<?php

declare(strict_types=1);

// Internal: started in the background by the desktop app. Usage: job.php <job-dir>

use SkWizard\Coordinator;
use SkWizard\JsonFile;

require dirname(__DIR__) . '/vendor/autoload.php';

$dir = $argv[1];
try {
    (new Coordinator($dir))->run();
} catch (\Throwable $e) {
    JsonFile::update("{$dir}/status.json", static function (array &$s) use ($e): void {
        $s['state'] = 'error';
        $s['note'] = $e->getMessage();
        $s['updated_at'] = time();
    });
    exit(1);
}
