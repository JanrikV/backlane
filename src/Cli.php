<?php

declare(strict_types=1);

namespace Backlane;

use InvalidArgumentException;
use Throwable;
use WP_CLI;

final readonly class Cli
{
    public function __construct(private DatabaseStore $store, private Worker $worker)
    {
    }

    /**
     * Process due jobs.
     *
     * ## OPTIONS
     *
     * [--queue=<queue>]
     * : Queue name. Default: default.
     *
     * [--limit=<limit>]
     * : Maximum jobs, 1 to 1000. Default: 25.
     *
     * [--seconds=<seconds>]
     * : Run budget, 1 to 300. Default: 20.
     *
     * [--lease=<lease>]
     * : Lease duration, greater than the run budget, up to 86400. Default: 300.
     *
     * @param list<string> $args
     * @param array<string, string> $options
     */
    public function run(array $args, array $options): void
    {
        try {
            $count = $this->worker->run(
                $options['queue'] ?? 'default',
                self::integer($options['limit'] ?? '25', 'limit'),
                self::integer($options['seconds'] ?? '20', 'seconds'),
                self::integer($options['lease'] ?? '300', 'lease'),
            );
        } catch (InvalidArgumentException $exception) {
            // Validation messages are our own and safe to show.
            WP_CLI::error($exception->getMessage());
            return;
        } catch (Throwable) {
            WP_CLI::error('Worker failed. Check the database connection.');
            return;
        }

        WP_CLI::success(sprintf('Processed %d job(s).', $count));
    }

    /**
     * List the latest 50 jobs without their payloads.
     *
     * @subcommand list
     */
    public function listing(): void
    {
        try {
            $rows = $this->store->recent();
        } catch (Throwable) {
            WP_CLI::error('Unable to read the queue.');
            return;
        }

        \WP_CLI\Utils\format_items(
            'table',
            $rows,
            ['id', 'type', 'queue', 'status', 'attempts', 'max_attempts', 'last_error'],
        );
    }

    /**
     * Retry a failed job with a fresh attempt budget.
     *
     * ## OPTIONS
     *
     * <id>
     * : Failed job ID.
     *
     * @param list<string> $args
     */
    public function retry(array $args): void
    {
        $id = filter_var($args[0] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            WP_CLI::error('Job ID must be a positive integer.');
            return;
        }

        try {
            $retried = $this->store->retry($id);
        } catch (Throwable) {
            WP_CLI::error('Unable to retry job.');
            return;
        }

        if (!$retried) {
            WP_CLI::error('No matching failed job.');
            return;
        }

        WP_CLI::success('Job queued for retry.');
    }

    private static function integer(string $value, string $option): int
    {
        $result = filter_var($value, FILTER_VALIDATE_INT);
        if ($result === false) {
            throw new InvalidArgumentException(sprintf('--%s must be an integer.', $option));
        }
        return $result;
    }
}
