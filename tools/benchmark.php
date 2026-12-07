<?php

declare(strict_types=1);

use Backlane\DatabaseStore;
use Backlane\Queue;
use Backlane\Registry;
use Backlane\Worker;

if (getenv('BACKLANE_TESTS') !== '1' || !$root = getenv('BACKLANE_WP_ROOT')) {
    throw new RuntimeException('Benchmark only on a disposable WordPress site with BACKLANE_TESTS=1.');
}

require $root . '/wp-load.php';

$db = $GLOBALS['wpdb'];
$store = new DatabaseStore($db);
$registry = new Registry();
$registry->register('benchmark.noop', static function (): void {
});
$queue = new Queue($store, $registry);
$worker = new Worker($store, $registry);
$name = 'benchmark.' . bin2hex(random_bytes(8));
$count = 1000;
$processed = 0;

try {
    $started = hrtime(true);
    for ($i = 0; $i < $count; $i++) {
        $queue->enqueue('benchmark.noop', ['id' => $i], $name);
    }
    $enqueueSeconds = (hrtime(true) - $started) / 1e9;
    $started = hrtime(true);
    do {
        $batch = $worker->run($name, limit: 1000, seconds: 20);
        $processed += $batch;
    } while ($batch > 0 && $processed < $count);
    $workSeconds = (hrtime(true) - $started) / 1e9;

    echo json_encode([
        'php' => PHP_VERSION,
        'database' => $db->db_version(),
        'jobs' => $count,
        'processed' => $processed,
        'enqueue_seconds' => round($enqueueSeconds, 3),
        'processing_seconds' => round($workSeconds, 3),
        'jobs_per_second' => round($processed / max($workSeconds, 0.001), 1),
        'peak_memory_bytes' => memory_get_peak_usage(true),
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} finally {
    $db->query($db->prepare('DELETE FROM %i WHERE queue = %s', $store->table(), $name));
}

if ($processed !== $count) {
    exit(1);
}
