<?php

declare(strict_types=1);

$config = require __DIR__ . '/../config.php';
date_default_timezone_set('Asia/Manila');

// CORS: the UI runs on port 8000, the API runs on port 8001
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, ['http://127.0.0.1:8000', 'http://localhost:8000'], true)) {
    header("Access-Control-Allow-Origin: $origin");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-TOKEN');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
}
$method = $_SERVER['REQUEST_METHOD'];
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

function send_json($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function api_base_url(): string
{
    $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '127.0.0.1') . '/api/';
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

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
require __DIR__ . '/news.php'; // uses helpers from events.php
require __DIR__ . '/news-categories.php';
require __DIR__ . '/announcements.php';
require __DIR__ . '/announcement-categories.php';
require __DIR__ . '/documents-file.php';
require __DIR__ . '/campuses.php';
require __DIR__ . '/colleges-departments.php';
require __DIR__ . '/programs.php';
require __DIR__ . '/faculty.php';
require __DIR__ . '/documents.php'; // uses save_attachment() from announcements.php
require __DIR__ . '/users.php';
require __DIR__ . '/dashboard.php';
require __DIR__ . '/messages.php';
require __DIR__ . '/homepage.php';
require __DIR__ . '/site-settings.php';
require __DIR__ . '/media-library.php';
require __DIR__ . '/public-site.php';
send_json(['message' => 'Not found.'], 404);
