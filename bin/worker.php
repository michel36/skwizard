<?php

declare(strict_types=1);

// Internal: started by the coordinator. Usage: worker.php <job-dir> <worker-id>

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    exit((new SkWizard\Worker($argv[1], (int) $argv[2]))->run());
} catch (\Throwable $e) {
    fwrite(STDERR, "Worker {$argv[2]} failed: {$e->getMessage()}\n");
    exit(1);
}
