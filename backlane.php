<?php

/**
 * Plugin Name: Backlane
 * Description: A Laravel-style persistent background job queue for WordPress.
 * Version: 1.0.0
 * Requires at least: 6.8
 * Requires PHP: 8.3
 * License: MIT
 * License URI: https://opensource.org/license/mit
 * Text Domain: backlane
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (PHP_VERSION_ID < 80300) {
    return;
}

require_once __DIR__ . '/autoload.php';
require_once __DIR__ . '/functions.php';

\Backlane\Plugin::boot(__FILE__);
