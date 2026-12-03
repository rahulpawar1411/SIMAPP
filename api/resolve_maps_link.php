<?php
/**
 * Resolve a pasted Google Maps / share link (or plain lat,lng) into coordinates.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../vendor/autoload.php';

use App\Services\AuthService;
use App\Services\MapsLocationParser;

try {
    AuthService::requireLogin();

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'POST required']);
        exit;
    }

    $raw = file_get_contents('php://input');
    $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $data = is_array($json) ? $json : $_POST;

    if (!AuthService::validateCsrfToken($data['csrf_token'] ?? null)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid security token']);
        exit;
    }

    $text = trim((string)($data['text'] ?? $data['url'] ?? $data['location_link'] ?? ''));
    if ($text === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Paste a Google Maps link first']);
        exit;
    }

    $parsed = MapsLocationParser::parse($text);
    if ($parsed === null) {
        http_response_code(422);
        echo json_encode([
            'ok' => false,
            'error' => 'Could not read location. Open Google Maps → Share → Copy link, then paste the full link here.',
        ]);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'latitude' => $parsed['lat'],
        'longitude' => $parsed['lng'],
        'location_link' => $parsed['url'] ?? null,
        'source' => $parsed['source'],
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not resolve maps link']);
}
