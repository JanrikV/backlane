# Backlane

A Laravel-style background job queue for WordPress. PHP **8.3+**, WordPress
**6.8+**, and MySQL **8.0+** or MariaDB **10.6+** with InnoDB are required.

Backlane has no production Composer dependencies. It uses its own indexed database
table, atomic per-job claims, bounded retries, WP-Cron, and optional WP-CLI.
The Tools → Job queue screen shows the latest 50 jobs without exposing payloads.

Test your handlers and hosting environment before deploying to production.

## Install

```sh
composer require janrikv/backlane
wp plugin activate backlane
```

The package type is `wordpress-plugin`, so [composer/installers](https://github.com/composer/installers)
places it in the plugins directory. Bedrock and similar setups include it already.
On a standard WordPress install, add it once to your project's `composer.json`:

```sh
composer require composer/installers
```

```json
"extra": {
    "installer-paths": {
        "wp-content/plugins/{$name}/": ["type:wordpress-plugin"]
    }
}
```

Without Composer, download `backlane-x.y.z.zip` from the
[latest release](https://github.com/JanrikV/backlane/releases/latest) and upload it
through Plugins → Add New → Upload Plugin.

## Multisite

On multisite, activate separately on each site. Network activation is deliberately
unsupported. Each activated site has its own table and cron events. Do not enqueue
into a switched site unless Backlane has been activated there.

## Register a handler

Put registration in a separate plugin or an mu-plugin. Handlers must be registered
on every request, including cron and CLI requests; not only in an admin callback.

```php
use Backlane\Job;
use Backlane\Registry;

add_action('backlane_register_handlers', static function (Registry $registry): void {
    $registry->register('customer.refresh', static function (array $data, Job $job): void {
        $customerId = $data['customer_id'] ?? null;
        if (!is_int($customerId) || $customerId < 1) {
            throw new InvalidArgumentException('Invalid customer ID.');
        }

        update_user_meta($customerId, 'customer_cache_stale', true);
    });
});
```

Larger jobs read better as classes, in the style of Laravel. Implement
`Backlane\Handler` and register the class name. The class is loaded at registration
but only instantiated when a job of that type runs, once per job, so its constructor
must not require arguments.

```php
use Backlane\Handler;
use Backlane\Job;

final class SendWelcomeEmail implements Handler
{
    public function handle(array $data, Job $job): void
    {
        $user = get_userdata((int) ($data['user_id'] ?? 0));
        if (!$user) {
            return;
        }

        if (!wp_mail($user->user_email, 'Welcome', 'Thanks for registering.')) {
            throw new RuntimeException('Mail failed.');
        }
    }
}

add_action('backlane_register_handlers', static function (Registry $registry): void {
    $registry->register('user.welcome', SendWelcomeEmail::class);
});
```

The second handler argument provides the job ID, queue, current attempt and attempt
limit. Throw an exception when a job should be retried. A normal return means
success; returning `false` or a `WP_Error` does **not** indicate failure.

## Enqueue

Registration runs at `init` priority 5. Enqueue after that point, for example in a
validated application action or an `init` callback at priority 10 or later:

```php
$id = backlane()->enqueue(
    'customer.refresh',
    ['customer_id' => 42],
    queue: 'default',
    delay: 60,
    maxAttempts: 5,
);
```

Split large work into chunks and store them in one atomic call. Either every job
is stored or none is:

```php
$count = backlane()->enqueueMany(
    'posts.import',
    [['offset' => 0, 'max' => 100], ['offset' => 100, 'max' => 100]],
    queue: 'imports',
);
```

- `enqueueMany()` accepts up to 1,000 payloads, validates all of them before
  writing, and returns the number of stored jobs. Do not call it inside your own
  open database transaction, because it starts one.
- Names are lowercase ASCII slugs of 1 to 64 characters: `a-z`, `0-9`, `_`, `.`, `-`.
- Payloads contain arrays, JSON-compatible scalars and null. Objects and resources
  are rejected. The encoded limit is 64 KiB with at most 30 levels of nesting.
- Store record IDs rather than copies of users, posts, credentials or large files.
- Delays range from zero to one year. Attempt limits range from 1 to 25.
- Enqueue returns the database ID and throws on invalid input or storage failure.
- This is a trusted PHP API, not an authorization boundary. Code exposing it through
  HTTP must enforce capabilities, nonces, validation and rate limits itself.

## Processing

WP-Cron checks the default queue once a minute. A run starts at most 25 jobs per
queue and uses a shared 20-second budget across queues. Each job gets a 300-second
lease. Workers stop starting new jobs at 80% of PHP's configured memory limit.
These are cooperative budgets: PHP cannot interrupt a running handler or prevent
it from exhausting memory on its own.

Named queues must be enabled explicitly for cron:

```php
add_filter('backlane_cron_queues', static fn (): array => ['default', 'imports']);
```

Queue order rotates each minute to reduce starvation. Ready jobs are claimed in
`available_at, id` order within each queue, not strict global FIFO. Parallel workers
may finish jobs in a different order.

WP-Cron depends on site traffic. For predictable scheduling, disable traffic-driven
cron and configure your host to run WordPress cron every minute, or use WP-CLI:

```sh
wp backlane run --queue=default --limit=100 --seconds=20 --lease=300
wp backlane list
wp backlane retry 123
```

[WP Crontrol](https://wordpress.org/plugins/wp-crontrol/) is useful for inspecting
the `backlane_run` event and triggering it manually during development.

The CLI is a one-shot worker, not a daemon. Run it from an external scheduler.
`retry` only accepts failed jobs and resets their attempt budget.

### Delivery and failures

Delivery is **at least once**, not exactly once. A claim is an atomic database
update, not a transient or object-cache lock. Only the current, unexpired lease
token can acknowledge or reschedule a running job.

If a process dies, a later worker recovers its expired lease. The claim has already
consumed an attempt. Recovery is limited to 100 expired jobs per run. If the attempt
budget is exhausted the job becomes `failed`; otherwise it becomes available again.

Handler failures retry after 30, 60, 120, 240 seconds and so on, capped at one hour, until the
attempt budget is exhausted. An unregistered handler or malformed stored JSON fails
in the same way. Only generic `handler_failed` and `lease_expired` codes are stored:
exception messages and traces are intentionally not persisted.

**Handlers must be idempotent.** A process can finish an external side effect and
crash before acknowledgement. A handler exceeding its lease can overlap a retry.
Use an application-level idempotency key for payments, email delivery or remote
writes. A database claim alone cannot prevent duplicate external effects.

Keep jobs short, split imports into chunks, and set HTTP timeouts below the lease.
If a handler genuinely needs longer, use CLI with a longer `--lease`. There is no
lease heartbeat, hard execution timeout, enqueue deduplication, cancellation,
priority scheduling or built-in recurring-job API.

## Storage and security

- One InnoDB table per site: `{prefix}backlane_jobs`.
- Separate indexes cover due claims, expired leases, retention and claim tokens.
- Payloads are JSON, never PHP serialization or executable class names.
- Job handlers must be explicitly registered in PHP.
- SQL values and identifiers are prepared with `wpdb`.
- The admin view requires `manage_options` and escapes displayed values.
- There are no public REST, AJAX or loopback execution endpoints.
- The admin view is read-only, so it has no state-changing form or nonce.
- Terminal jobs, including their payloads, are retained for 30 days. Daily cleanup
  deletes up to 10,000 rows in batches of 500; very high-volume sites need more
  frequent cleanup runs.
  Failed jobs older than retention are deleted too; inspect them before that point.
- Pending and running jobs are not deleted by retention. Monitor queue growth.
- Deactivation removes cron events but keeps data. Uninstall also keeps data.
  Deliberate manual table removal is required after you have backed up or exported
  anything you want to preserve.

Payloads are **not encrypted**. WordPress database administrators, backups and
database-level query logs can expose them. Do not put secrets in the queue.
Handlers run as application code, not as the user who enqueued the job. Perform
any necessary authorization and payload validation in the application layer.
No third-party security audit has been performed.

## Development

```sh
composer install
composer validate --strict
composer audit
composer check
```

The lockfile pins development dependencies. `composer check` runs PHPUnit,
PHPStan at level 8, and PSR-12 checks. Runtime code uses a small local autoloader,
so development packages and Composer's autoloader are not shipped in the archive.

Integration tests require a **disposable**, installed WordPress site with Backlane
active. The script truncates that site's queue table:

```sh
BACKLANE_TESTS=1 BACKLANE_WP_ROOT=/path/to/disposable/wordpress php tests/Integration/run.php
```

The integration suite checks the actual schema and SQL, due ordering, delays,
attempt budgets, stale-owner protection, recovery, failure handling, safe payload
storage, admin authorization and escaping, retention, activation lifecycle and
four concurrent PHP claim processes.
CI runs unit/static/style checks on PHP 8.3, 8.4 and 8.5 and MySQL 8.4 integration tests
against WordPress 6.8 and the latest release. MariaDB compatibility still requires
an environment-specific integration run.

For a repeatable 1,000-job no-op throughput check on the same disposable site:

```sh
BACKLANE_TESTS=1 BACKLANE_WP_ROOT=/path/to/disposable/wordpress php tools/benchmark.php
```

This reports enqueue time, processing time and peak memory, then deletes only its
own uniquely named fixture queue. Results depend on the database, storage,
WordPress plugins and handler workload; they are not production capacity promises.

## Alternatives

If you need a mature, broadly deployed queue with a richer administration interface,
evaluate [Action Scheduler](https://actionscheduler.org/).

## License

MIT, compatible with WordPress's GPL.
