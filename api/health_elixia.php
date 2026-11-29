<?php
/**
 * Alias for monitors that still call /api/health_elixia.php.
 * Same JSON + HTTP status as health.php (no redirect — clients/monitors that
 * do not follow 302 still get a proper body).
 *
 * @see api/health.php
 */
require __DIR__ . '/health.php';
