<?php

declare(strict_types=1);

namespace Backlane;

use Throwable;

final readonly class Admin
{
    public function __construct(private DatabaseStore $store)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_management_page(
                __('Backlane job queue', 'backlane'),
                __('Job queue', 'backlane'),
                'manage_options',
                'backlane',
                $this->render(...),
            );
        });
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to view this page.', 'backlane'));
        }

        echo '<div class="wrap"><h1>' . esc_html__('Backlane job queue', 'backlane') . '</h1>';
        echo '<p>' . esc_html__('Latest 50 jobs. Payloads are never displayed here.', 'backlane') . '</p>';

        try {
            $rows = $this->store->recent();
        } catch (Throwable) {
            echo '<p>' . esc_html__('The queue is currently unavailable.', 'backlane') . '</p></div>';
            return;
        }

        $columns = [
            'id' => __('ID', 'backlane'),
            'type' => __('Type', 'backlane'),
            'queue' => __('Queue', 'backlane'),
            'status' => __('Status', 'backlane'),
            'attempts' => __('Attempts', 'backlane'),
            'max_attempts' => __('Limit', 'backlane'),
            'available_at' => __('Available (UTC)', 'backlane'),
            'last_error' => __('Error code', 'backlane'),
        ];
        echo '<table class="widefat striped"><thead><tr>';
        foreach ($columns as $label) {
            echo '<th scope="col">' . esc_html($label) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($columns as $key => $label) {
                $value = $key === 'available_at'
                    ? gmdate('Y-m-d H:i:s', (int) $row[$key])
                    : (string) ($row[$key] ?? '');
                echo '<td>' . esc_html($value) . '</td>';
            }
            echo '</tr>';
        }
        if ($rows === []) {
            echo '<tr><td colspan="' . count($columns) . '">' . esc_html__('No jobs yet.', 'backlane') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
