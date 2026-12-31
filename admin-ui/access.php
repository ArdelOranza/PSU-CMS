<?php

declare(strict_types=1);

function denyAdminPage(int $status, string $message): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, private');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Admin access</title><body><p>'
        . htmlspecialchars($message, ENT_QUOTES, 'UTF-8')
        . '</p></body></html>';
    exit;
}

function redirectToLogin(string $loginPath): never
{
    header('Cache-Control: no-store, private');
    header('Pragma: no-cache');
    header('Location: ' . $loginPath, true, 302);
    exit;
}

$relativePath = $_GET['file'] ?? null;
if (! is_string($relativePath)
    || ! preg_match('~\A[A-Za-z0-9][A-Za-z0-9._/-]*\.html\z~', $relativePath)
    || preg_match('~(?:\A|/)\.\.?(/|\z)|\\\\~', $relativePath)) {
    denyAdminPage(404, 'Page not found.');
}

$adminRoot = realpath(__DIR__);
$pagePath = realpath(__DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath));
if ($adminRoot === false
    || $pagePath === false
    || ! str_starts_with($pagePath, $adminRoot . DIRECTORY_SEPARATOR)
    || ! is_file($pagePath)) {
    denyAdminPage(404, 'Page not found.');
}

$loginPath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/admin-ui/access.php'), '/\\') . '/login/login-sc.html';

// Verify the API session directly instead of making an HTTP loopback request.
// This works with the built-in dev router and on a same-origin Apache deploy
// without requiring a separate API listener on port 8001.
$configFile = dirname(__DIR__) . '/config.php';
if (! is_file($configFile)) {
    denyAdminPage(503, 'Sign-in verification is unavailable. Please try again.');
}
try {
    $config = require $configFile;
} catch (Throwable $e) {
    denyAdminPage(503, 'Sign-in verification is unavailable. Please try again.');
}
if (! is_array($config)) {
    denyAdminPage(503, 'Sign-in verification is unavailable. Please try again.');
}
$dbHost = $config['db_host'] ?? null;
$dbName = $config['db_name'] ?? null;
$dbUser = $config['db_user'] ?? null;
$dbPass = $config['db_pass'] ?? '';
if (! is_string($dbHost) || $dbHost === ''
    || ! is_string($dbName) || $dbName === ''
    || ! is_string($dbUser)
    || ! is_string($dbPass)) {
    denyAdminPage(503, 'Sign-in verification is unavailable. Please try again.');
}

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    denyAdminPage(503, 'Sign-in verification is unavailable. Please try again.');
}

session_name('psu_api');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
session_start();
$userId = $_SESSION['user_id'] ?? 0;
if (! is_int($userId) && ! (is_string($userId) && ctype_digit($userId))) {
    redirectToLogin($loginPath);
}

try {
    $statement = $pdo->prepare("SELECT user_id FROM users WHERE user_id = ? AND status = 'active'");
    $statement->execute([(int) $userId]);
    $active = $statement->fetchColumn() !== false;
} catch (Throwable $e) {
    denyAdminPage(503, 'Sign-in verification is unavailable. Please try again.');
}
if ((int) $userId <= 0 || ! $active) {
    redirectToLogin($loginPath);
}

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
readfile($pagePath);
