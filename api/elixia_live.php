<?php
/**
 * JSON: Elixia live row for one Unique Freezer ID.
 * GET ?unique_id=DF-...&refresh=1
 */
require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\AppConfig;
use App\Services\AuthService;
use App\Services\ElixiaVtsService;
use App\Services\AppLogger;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    AuthService::requireLogin();
    // Single-device lookup used on store profile — allow Assets or Live tracking chip
    if (!AuthService::canFeature('menu_tracking_view') && !AuthService::canFeature('menu_assets_view')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'found' => false, 'error' => 'Access denied for Elixia live data.']);
        exit;
    }

    if (!AppConfig::ELIXIA_VTS_ENABLED) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'found' => false, 'error' => 'Elixia VTS is disabled.']);
        exit;
    }

    $uniqueId = trim((string)($_GET['unique_id'] ?? $_GET['id'] ?? ''));
    if ($uniqueId === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'found' => false, 'error' => 'unique_id is required.']);
        exit;
    }

    $force = !empty($_GET['refresh']) || !empty($_GET['force']);
    $match = ElixiaVtsService::findByUniqueFreezerId($uniqueId, $force);
    $device = is_array($match['device'] ?? null) ? $match['device'] : null;
    $active = false;
    if ($device) {
        $st = strtolower(trim((string)($device['status'] ?? $device['status_new'] ?? '')));
        $ign = $device['ignition'] ?? null;
        if ($st !== '' && (str_contains($st, 'inactive') || str_contains($st, 'offline') || str_contains($st, 'ignition off'))) {
            $active = false;
        } elseif (
            str_contains($st, 'ignition on')
            || str_contains($st, 'idle')
            || str_contains($st, 'active')
            || str_contains($st, 'running')
            || str_contains($st, 'moving')
            || str_contains($st, 'online')
            || (string)$ign === '1'
            || $ign === 1
        ) {
            $active = true;
        }
    }

    echo json_encode([
        'ok' => !empty($match['ok']),
        'found' => !empty($match['found']),
        'device' => $device,
        'active' => $active,
        'error' => $match['error'] ?? null,
        'unique_id' => $uniqueId,
        'normalized_id' => ElixiaVtsService::normalizeId($uniqueId),
        'fresh' => $force,
    ]);
} catch (Throwable $e) {
    AppLogger::exception($e, 'api.elixia_live');
    http_response_code(500);
    echo json_encode(['ok' => false, 'found' => false, 'error' => 'Server error loading Elixia data.']);
}
