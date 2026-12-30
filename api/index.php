<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require __DIR__ . '/helpers/http.php';
require __DIR__ . '/helpers/sanitize.php';
require __DIR__ . '/helpers/uploads.php';
require __DIR__ . '/helpers/content.php';

set_exception_handler(function (Throwable $e): void {
    error_log('PSU API error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    send_json(['message' => 'Internal server error.'], 500);
});

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');

$config = require __DIR__ . '/../config.php';
date_default_timezone_set('Asia/Manila');

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (strpos($path, '/api/public/') !== 0) {
    header('Cache-Control: no-store, private');
}

// CORS origins come from config.php (defaulting to local dev UI origins)
$allowedOrigins = is_array($config['cors_origins'] ?? null)
    ? $config['cors_origins']
    : ['http://127.0.0.1:8000', 'http://localhost:8000'];
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-TOKEN');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$pdo = new PDO(
    "mysql:host={$config['db_host']};dbname={$config['db_name']};charset=utf8mb4",
    $config['db_user'],
    $config['db_pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

if ($method === 'GET' && $path === '/api/public/events') {
    require __DIR__ . '/public-events.php';
}
if ($method === 'GET' && preg_match('#^/api/public/media/(\d+)$#', $path, $m)) {
    $mediaId = (int) $m[1];
    require __DIR__ . '/public-media.php';
}

require __DIR__ . '/auth.php';
require __DIR__ . '/event-categories.php';
require __DIR__ . '/events.php';
require __DIR__ . '/news.php';
require __DIR__ . '/news-categories.php';
require __DIR__ . '/announcements.php';
require __DIR__ . '/announcement-categories.php';
require __DIR__ . '/documents-file.php';
require __DIR__ . '/campuses.php';
require __DIR__ . '/colleges-departments.php';
require __DIR__ . '/programs.php';
require __DIR__ . '/faculty.php';
require __DIR__ . '/documents.php';
require __DIR__ . '/users.php';
require __DIR__ . '/dashboard.php';
require __DIR__ . '/messages.php';
require __DIR__ . '/homepage.php';
require __DIR__ . '/site-settings.php';
require __DIR__ . '/media-library.php';
require __DIR__ . '/public-site.php';
send_json(['message' => 'Not found.'], 404);
