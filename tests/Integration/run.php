<?php

declare(strict_types=1);

use Backlane\DatabaseStore;
use Backlane\Admin;
use Backlane\Registry;
use Backlane\Schema;
use Backlane\Worker;

if (getenv('BACKLANE_TESTS') !== '1') {
    throw new RuntimeException('Run only against a disposable WordPress database with BACKLANE_TESTS=1.');
}

if (!defined('ABSPATH')) {
    require getenv('BACKLANE_WP_ROOT') . '/wp-load.php';
}

$db = $GLOBALS['wpdb'];
$store = new DatabaseStore($db);
$table = $store->table();
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$status = static fn (int $id): string => (string) $db->get_var(
    $db->prepare('SELECT status FROM %i WHERE id = %d', $table, $id),
);

// The environment gate above is required because this fixture owns the test table.
$db->query($db->prepare('TRUNCATE TABLE %i', $table));
Schema::install($db);
Schema::install($db);
$assert(get_option('backlane_schema_version') === Schema::VERSION, 'Schema upgrades are idempotent.');
$assert(wp_next_scheduled('backlane_run') !== false, 'Activation schedules the worker.');
$assert(wp_next_scheduled('backlane_cleanup') !== false, 'Activation schedules retention.');

$now = time();
$first = $store->insert('example', 'default', '[]', $now - 1, 3);
$second = $store->insert('example', 'default', '[]', $now - 1, 3);
$store->insert('example', 'later', '[]', $now + 3600, 3);
$a = $store->claim('default', $now, 300);
$b = $store->claim('default', $now, 300);
$assert($a?->id === $first && $b?->id === $second, 'Ready jobs use stable due-date ordering.');
$assert($a->token !== $b->token, 'Claims have independent tokens.');
$assert($store->claim('default', $now, 300) === null, 'Running jobs cannot be claimed twice.');
$assert($store->claim('later', $now, 300) === null, 'Delayed jobs are not claimed early.');
$assert($store->complete($a, $now), 'A live owner can complete.');
$assert(!$store->complete($a, $now), 'Completion cannot be repeated.');
$assert($store->fail($b, $now, $now + 30), 'A live owner can reschedule.');
$assert($store->claim('default', $now, 300) === null, 'Retry delay is respected.');
$b2 = $store->claim('default', $now + 30, 10);
$assert($b2?->attempts === 2, 'Claiming increments attempts.');
$assert(!$store->complete($b2, $now + 40), 'An expired owner cannot complete.');
$assert($store->recover($now + 40) === 1, 'Expired claims are recovered.');
$b3 = $store->claim('default', $now + 40, 10);
$assert($b3?->attempts === 3, 'Recovery preserves the attempt budget.');
$assert(!$store->fail($b2, $now + 41, $now + 60), 'An old token cannot modify a new claim.');
$assert(!$store->complete($b2, $now + 41), 'An old token cannot complete a new claim.');
$assert($store->recover($now + 50) === 1 && $status($second) === 'failed', 'Exhausted leases fail permanently.');
$assert($store->retry($second), 'Failed jobs can be retried.');
$assert(!$store->retry($first), 'Completed jobs cannot be retried accidentally.');
$retried = $store->claim('default', $now + 50, 300);
$assert($retried?->attempts === 1, 'Manual retry resets attempts.');
$store->complete($retried, $now + 50);

$registry = new Registry();
$registry->register('breaks', static function (): void {
    throw new RuntimeException('password=do-not-persist');
});
$failed = $store->insert('breaks', 'failures', '[]', $now, 1);
$assert((new Worker($store, $registry))->run('failures') === 1, 'Worker executes registered jobs.');
$assert($status($failed) === 'failed', 'Final handler failure is terminal.');
$error = $db->get_var($db->prepare('SELECT last_error FROM %i WHERE id = %d', $table, $failed));
$assert($error === 'handler_failed', 'Exception messages do not enter storage.');

$injection = "x'); DROP TABLE users; --";
$injected = $store->insert('example', 'safe', json_encode([$injection]), $now, 1);
$assert(
    $db->get_var($db->prepare('SELECT payload FROM %i WHERE id = %d', $table, $injected)) === json_encode([$injection]),
    'Payloads are safely parameterized.',
);
$assert(!array_key_exists('payload', $store->recent()[0]), 'Inspection never returns payloads.');

$unsafe = '<script>alert(1)</script>';
$store->insert($unsafe, 'inspection', '[]', $now, 1);
wp_set_current_user(1);
ob_start();
(new Admin($store))->render();
$html = ob_get_clean();
$assert(str_contains($html, esc_html($unsafe)), 'Admin values are escaped.');
$assert(!str_contains($html, $unsafe), 'Raw HTML cannot reach the admin table.');

$dieHandler = static fn (): Closure => static function (): void {
    throw new RuntimeException('access-denied');
};
add_filter('wp_die_handler', $dieHandler);
wp_set_current_user(0);
$denied = false;
try {
    (new Admin($store))->render();
} catch (RuntimeException $exception) {
    $denied = $exception->getMessage() === 'access-denied';
} finally {
    remove_filter('wp_die_handler', $dieHandler);
}
$assert($denied, 'Unauthenticated users cannot view the queue.');

for ($i = 0; $i < 40; $i++) {
    $store->insert('example', 'concurrency-test', '[]', $now, 3);
}
$processes = [];
for ($i = 0; $i < 4; $i++) {
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/claim.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start concurrency test.');
    }
    fclose($pipes[0]);
    $processes[] = [$process, $pipes];
}
$ids = [];
foreach ($processes as [$process, $pipes]) {
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $assert(proc_close($process) === 0, 'Concurrent worker failed: ' . $errors);
    $ids = array_merge($ids, json_decode($output, true, flags: JSON_THROW_ON_ERROR));
}
$assert(count($ids) === 40 && count(array_unique($ids)) === 40, 'Concurrent workers each own distinct jobs.');

$db->query($db->prepare(
    "UPDATE %i SET finished_at = %d WHERE status IN ('completed', 'failed')",
    $table,
    $now - 40 * DAY_IN_SECONDS,
));
$assert($store->prune($now - 30 * DAY_IN_SECONDS) === 43, 'Retention removes old terminal jobs only.');
$assert($status($injected) === 'pending', 'Retention preserves pending jobs.');

require_once ABSPATH . 'wp-admin/includes/plugin.php';
deactivate_plugins('backlane/backlane.php');
$assert(wp_next_scheduled('backlane_run') === false, 'Deactivation removes worker events.');
$assert(wp_next_scheduled('backlane_cleanup') === false, 'Deactivation removes cleanup events.');
$assert($status($injected) === 'pending', 'Deactivation preserves queue data.');
$activated = activate_plugin('backlane/backlane.php');
$assert(!is_wp_error($activated) && wp_next_scheduled('backlane_run') !== false, 'Reactivation restores scheduling.');

echo sprintf("Integration: %d checks passed.\n", $checks);
