<?php
/**
 * Approvals removed — redirect old bookmarks.
 */
require_once __DIR__ . '/vendor/autoload.php';

use App\Services\AuthService;

AuthService::requireLogin();
header('Location: ' . AuthService::homeUrl());
exit;
