<?php

declare(strict_types=1);

namespace Backlane;

use RuntimeException;
use wpdb;

final class Schema
{
    public const string VERSION = '1';

    public static function install(wpdb $db): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table = $db->prefix . 'backlane_jobs';
        $collation = $db->get_charset_collate();

        dbDelta("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(64) NOT NULL,
            queue varchar(64) NOT NULL,
            payload mediumtext NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'pending',
            attempts smallint unsigned NOT NULL DEFAULT 0,
            max_attempts smallint unsigned NOT NULL DEFAULT 3,
            available_at bigint(20) unsigned NOT NULL,
            created_at bigint(20) unsigned NOT NULL,
            finished_at bigint(20) unsigned NOT NULL DEFAULT 0,
            token varchar(32) DEFAULT NULL,
            lease_until bigint(20) unsigned DEFAULT NULL,
            last_error varchar(32) DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            KEY claim (status, queue, available_at, id),
            KEY recovery (status, lease_until, id),
            KEY retention (status, finished_at, id)
        ) ENGINE=InnoDB {$collation};");

        if ($db->last_error !== '') {
            throw new RuntimeException('Unable to install queue schema.');
        }

        update_option('backlane_schema_version', self::VERSION, true);
    }
}
