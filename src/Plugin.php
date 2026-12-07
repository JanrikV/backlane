<?php

declare(strict_types=1);

namespace Backlane;

use LogicException;
use Throwable;

final class Plugin
{
    public const string RUN_HOOK = 'backlane_run';
    public const string CLEANUP_HOOK = 'backlane_cleanup';

    private const int RUN_SECONDS = 20;
    private const int RETENTION_DAYS = 30;
    private const int CLEANUP_BATCHES = 20;

    private static ?Queue $queue = null;

    public static function queue(): Queue
    {
        return self::$queue ?? throw new LogicException('Backlane has not been booted.');
    }

    public static function boot(string $file): void
    {
        global $wpdb;

        $store = new DatabaseStore($wpdb);
        $registry = new Registry();
        $worker = new Worker($store, $registry);
        self::$queue = new Queue($store, $registry);

        add_filter('cron_schedules', static function (array $schedules): array {
            $schedules['backlane_minute'] = ['interval' => 60, 'display' => __('Every minute (Backlane)', 'backlane')];
            return $schedules;
        });

        register_activation_hook($file, static function (bool $networkWide) use ($wpdb): void {
            if ($networkWide) {
                wp_die(esc_html__('Activate Backlane separately on each site.', 'backlane'));
            }
            Schema::install($wpdb);
            self::schedule();
        });

        register_deactivation_hook($file, static function (): void {
            wp_clear_scheduled_hook(self::RUN_HOOK);
            wp_clear_scheduled_hook(self::CLEANUP_HOOK);
        });

        add_action('init', static function () use ($wpdb, $registry): void {
            if (get_option('backlane_schema_version') !== Schema::VERSION) {
                try {
                    Schema::install($wpdb);
                } catch (Throwable) {
                    // Never break page loads over a failed upgrade; the next request retries.
                    error_log('Backlane: schema installation failed.');
                }
            }
            do_action('backlane_register_handlers', $registry);
            self::schedule();
        }, 5);

        add_action(self::RUN_HOOK, static function () use ($worker): void {
            self::runCron($worker);
        });

        add_action(self::CLEANUP_HOOK, static function () use ($store): void {
            $before = time() - self::RETENTION_DAYS * DAY_IN_SECONDS;
            try {
                // Small batches keep each DELETE short on large tables.
                for ($i = 0; $i < self::CLEANUP_BATCHES; $i++) {
                    if ($store->prune($before) < DatabaseStore::PRUNE_BATCH) {
                        break;
                    }
                }
            } catch (Throwable) {
                error_log('Backlane: cleanup could not finish.');
            }
        });

        if (is_admin()) {
            (new Admin($store))->register();
        }
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('backlane', new Cli($store, $worker));
        }
    }

    private static function runCron(Worker $worker): void
    {
        $queues = apply_filters('backlane_cron_queues', ['default']);
        if (!is_array($queues)) {
            return;
        }
        $queues = array_values(array_unique(array_filter($queues, is_string(...))));
        if ($queues === []) {
            return;
        }

        // One run budget covers all queues; rotate the start so later queues are not starved.
        $offset = intdiv(time(), 60) % count($queues);
        $queues = array_merge(array_slice($queues, $offset), array_slice($queues, 0, $offset));
        $started = hrtime(true);

        foreach ($queues as $queue) {
            $remaining = self::RUN_SECONDS - (int) ((hrtime(true) - $started) / 1e9);
            if ($remaining < 1) {
                break;
            }
            try {
                $worker->run($queue, seconds: $remaining);
            } catch (Throwable) {
                error_log('Backlane: worker could not finish its run.');
            }
        }
    }

    private static function schedule(): void
    {
        if (!wp_next_scheduled(self::RUN_HOOK)) {
            wp_schedule_event(time() + 60, 'backlane_minute', self::RUN_HOOK);
        }
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', self::CLEANUP_HOOK);
        }
    }
}
