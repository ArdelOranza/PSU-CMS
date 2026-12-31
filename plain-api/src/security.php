<?php
declare(strict_types=1);

const SESSION_IDLE_SECONDS = 7200;

function securityHeaders(): void
{
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, private');
}

/** Host and method-override checks, then CORS. */
function guardRequest(): void
{
    $host = strtolower((string) preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST'] ?? ''));
    $allowed = array_merge(['127.0.0.1', 'localhost'], config()['allowed_hosts'] ?? []);
    if (!in_array($host, array_map('strtolower', $allowed), true)) {
        fail(400, 'Untrusted host.');
    }

    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if (in_array($origin, config()['allowed_origins'], true)) {
        header("Access-Control-Allow-Origin: $origin");
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Expose-Headers: X-Next-Page');
        header('Vary: Origin');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, X-Requested-With, Accept, X-CSRF-TOKEN');
        header('Access-Control-Max-Age: 600');
        http_response_code(204);
        exit;
    }

    if (isset($_GET['_method']) || isset($_POST['_method']) || isset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
        fail(400, 'HTTP method override is not supported.');
    }
}

function normalAddress(string $address): string
{
    $packed = @inet_pton(trim($address));
    return $packed === false ? '' : (string) inet_ntop($packed);
}

/** Whether the request says it was passed on for someone else. */
function wasForwarded(array $server): bool
{
    return isset($server['HTTP_X_FORWARDED_FOR']) || isset($server['HTTP_X_REAL_IP'])
        || isset($server['HTTP_FORWARDED']);
}

/** Whether the connection itself comes from a proxy listed in the trusted_proxies setting. */
function fromTrustedProxy(array $server, array $proxies): bool
{
    $remote = normalAddress($server['REMOTE_ADDR'] ?? '');
    return $remote !== '' && in_array($remote, array_map('normalAddress', $proxies), true);
}

/**
 * The visitor's address. X-Forwarded-For is read only from a trusted proxy, from the right,
 * because anything further left can be made up by the visitor. Returns '' if it cannot be told.
 */
function clientAddress(array $server, array $proxies): string
{
    $remote = normalAddress($server['REMOTE_ADDR'] ?? '');
    if (!fromTrustedProxy($server, $proxies)
        || (!wasForwarded($server) && !isset($server['HTTP_X_FORWARDED_PROTO']))) {
        return $remote;
    }
    $trusted = array_map('normalAddress', $proxies);
    $address = '';
    foreach (array_reverse(explode(',', $server['HTTP_X_FORWARDED_FOR'] ?? '')) as $hop) {
        $address = normalAddress($hop);
        if ($address === '' || !in_array($address, $trusted, true)) {
            break;
        }
    }
    return $address;
}

/** A request passed on by an unlisted proxy never counts as coming from this computer. */
function fromThisComputer(array $server, array $proxies = []): bool
{
    if (!fromTrustedProxy($server, $proxies) && wasForwarded($server)) {
        return false;
    }
    return in_array(clientAddress($server, $proxies), ['127.0.0.1', '::1'], true);
}

/** Whether the visitor used HTTPS. A trusted proxy reports this in X-Forwarded-Proto. */
function usedHttps(array $server, array $proxies): bool
{
    if (fromTrustedProxy($server, $proxies)
        && (wasForwarded($server) || isset($server['HTTP_X_FORWARDED_PROTO']))) {
        return strtolower($server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }
    return !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';
}

/**
 * Sign-in, CMS and contact routes: open to this computer, and to other visitors only over HTTPS
 * with a secure session cookie.
 */
function connectionAllowed(array $server, bool $secureCookie, array $proxies = []): bool
{
    return fromThisComputer($server, $proxies) || (usedHttps($server, $proxies) && $secureCookie);
}

function requireSafeConnection(): void
{
    if (!connectionAllowed($_SERVER, (bool) config()['secure_cookie'], config()['trusted_proxies'] ?? [])) {
        fail(403, 'Forbidden.');
    }
}

/**
 * Creating the first administrator stays on this computer: a localhost address, and no sign
 * that a proxy passed the request on for someone else.
 */
function setupAllowed(array $server): bool
{
    $host = strtolower((string) preg_replace('/:\d+$/', '', $server['HTTP_HOST'] ?? ''));
    return fromThisComputer($server)
        && in_array($host, ['127.0.0.1', 'localhost'], true)
        && !isset($server['HTTP_X_FORWARDED_FOR'])
        && !isset($server['HTTP_X_REAL_IP'])
        && !isset($server['HTTP_FORWARDED']);
}

function startSession(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) SESSION_IDLE_SECONDS);
    session_save_path(__DIR__ . '/../storage/sessions');
    session_name('psu_cms_session');
    session_set_cookie_params([
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => config()['secure_cookie'],
    ]);
    session_start();

    if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > SESSION_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['seen'] = time();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

/** For POST, PUT, PATCH and DELETE: size, content type and CSRF token. */
function checkMutation(): void
{
    if (in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
        return;
    }
    $limit = 8 * 1024 * 1024;
    $length = $_SERVER['CONTENT_LENGTH'] ?? '';
    if ($length !== '' && !ctype_digit($length)) {
        fail(400, 'The Content-Length header is invalid.');
    }
    if ((int) $length > $limit || strlen((string) file_get_contents('php://input')) > $limit) {
        fail(413, 'The request payload is too large.');
    }
    if (!str_contains(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        fail(415, 'Mutating requests must use application/json.');
    }
    if (array_key_exists('_method', input())) {
        fail(400, 'HTTP method override is not supported.');
    }
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        fail(419, 'Your session has expired. Refresh and sign in again.');
    }
}

/** Map the stored role (or role name) to admin, editor or author. */
function normalizeRole(?string $role, ?string $roleName): ?string
{
    $stored = trim((string) $role);
    $key = strtolower($stored !== '' ? $stored : (string) $roleName);
    return match ($key) {
        'super administrator', 'administrator' => 'admin',
        'admin' => $stored !== '' ? 'admin' : null,
        'editor' => 'editor',
        'author' => 'author',
        default => $stored !== '' ? $stored : null,
    };
}

function findUser(string $where, array $params): ?array
{
    $user = query(
        "SELECT u.user_id, u.full_name, u.email, u.password_hash, u.role, u.status, r.name AS role_name
         FROM users u LEFT JOIN roles r ON r.role_id = u.role_id WHERE $where LIMIT 1",
        $params
    )->fetch();
    if (!$user) {
        return null;
    }
    $user['role'] = normalizeRole($user['role'], $user['role_name']);
    return $user;
}

/**
 * Authors may change only their own records and, where there is a status, only drafts.
 * $id is null for a new record. $newStatus is the status being saved.
 */
function limitAuthor(array $user, string $table, string $idColumn, ?int $id, mixed $newStatus = null,
    string $ownerColumn = 'created_by'): void
{
    if ($user['role'] !== 'author') {
        return;
    }
    if ($newStatus !== null && $newStatus !== 'draft') {
        fail(403, 'Authors can only save drafts. Ask an editor to publish.');
    }
    if ($id === null) {
        return;
    }
    $row = query("SELECT * FROM $table WHERE $idColumn = ?", [$id])->fetch() ?: fail(404, 'Record not found.');
    if ((int) $row[$ownerColumn] !== (int) $user['user_id']) {
        fail(403, 'Authors can only change their own work.');
    }
    if (isset($row['status']) && $row['status'] !== 'draft') {
        fail(403, 'Authors can only change drafts. Ask an editor to make this change.');
    }
}

function limitAccessLevel(array $user, mixed $level): void
{
    if ($user['role'] === 'author' && $level === 'public') {
        fail(403, 'Authors cannot make documents public. Ask an editor.');
    }
}

/** An author's own upload is locked once it is public or part of published content. */
function limitAuthorDocument(array $user, int $id): void
{
    limitAuthor($user, 'documents', 'document_id', $id);
    if ($user['role'] === 'author'
        && value('SELECT 1 FROM documents d WHERE d.document_id = ? AND ' . documentRules()[2], [$id])) {
        fail(403, 'This document is public. Ask an editor to make this change.');
    }
}

/** Changes whenever the password changes, which ends other sessions. */
function passwordStamp(string $hash): string
{
    return hash('sha256', $hash);
}

function signIn(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['user_id'];
    $_SESSION['stamp'] = passwordStamp($user['password_hash']);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/** The signed-in user, or a 401. Disabled accounts are rejected too. */
function requireUser(): array
{
    $id = $_SESSION['user_id'] ?? null;
    $user = $id ? findUser("u.user_id = ? AND u.status = 'active'", [$id]) : null;
    if (!$user || !hash_equals(passwordStamp($user['password_hash']), $_SESSION['stamp'] ?? '')) {
        fail(401, 'Unauthenticated.');
    }
    return $user;
}

/** Use in later routes: requireRole($user, 'admin'); */
function requireRole(array $user, string ...$roles): void
{
    if (!in_array(strtolower((string) $user['role']), $roles, true)) {
        fail(403, 'You do not have permission for this action.');
    }
}

/** Failed-login counter stored in a small locked file. */
function throttle(string $key, string $action): int
{
    $file = fopen(__DIR__ . '/../storage/throttle/' . sha1($key), 'c+');
    flock($file, LOCK_EX);
    $data = json_decode((string) stream_get_contents($file), true);
    if (!is_array($data) || $data['expires'] < time()) {
        $data = ['count' => 0, 'expires' => time() + 900];
    }
    if ($action === 'hit') {
        $data['count']++;
    } elseif ($action === 'clear') {
        $data['count'] = 0;
    }
    ftruncate($file, 0);
    rewind($file);
    fwrite($file, json_encode($data));
    fclose($file);
    return $data['count'];
}
