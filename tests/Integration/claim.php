<?php

declare(strict_types=1);

if (getenv('BACKLANE_TESTS') !== '1' || !$root = getenv('BACKLANE_WP_ROOT')) {
    exit(1);
}

require $root . '/wp-load.php';

$store = new \Backlane\DatabaseStore($GLOBALS['wpdb']);
$ids = [];
while ($job = $store->claim('concurrency-test', time(), 300)) {
    $ids[] = $job->id;
    usleep(random_int(1000, 10000));
    if (!$store->complete($job, time())) {
        throw new RuntimeException('Lost a live lease.');
    }
}
echo json_encode($ids, JSON_THROW_ON_ERROR);
