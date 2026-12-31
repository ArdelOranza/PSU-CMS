<?php
// Login, logout, current user. Included by index.php ($pdo, $config, $path, $method come from there)

$sessionTimeout = max(0, (int) ($config['session_timeout'] ?? 7200));

ini_set('session.use_strict_mode', '1');
session_name('psu_api'); // so it does not clash with the root site's session
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'path' => '/',
    'secure' => api_is_https($config),
]);
session_start();

if ($sessionTimeout > 0 && !empty($_SESSION['user_id'])) {
    $last = (int) ($_SESSION['last_activity'] ?? 0);
    if ($last > 0 && (time() - $last) > $sessionTimeout) {
        $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
        session_regenerate_id(true);
    } else {
        $_SESSION['last_activity'] = time();
    }
}

function rotate_csrf_token(): void
{
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

if (empty($_SESSION['csrf'])) {
    rotate_csrf_token();
}

function check_csrf_header(): void
{
    $sessionToken = (string) ($_SESSION['csrf'] ?? '');
    $headerToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($sessionToken === '' || $headerToken === '' || !hash_equals($sessionToken, $headerToken)) {
        send_json(['message' => 'Your session has expired. Refresh and sign in again.'], 419);
    }
}

// Failed-login counter saved in a temp file (15-minute window) with opportunistic GC
function login_attempts(string $key, string $action = 'count'): int
{
    $dir = sys_get_temp_dir();
    $now = time();
    if ($action === 'hit' && random_int(1, 100) === 1) {
        foreach (glob($dir . '/psu_login_*') ?: [] as $old) {
            if (@filemtime($old) < $now - 900) {
                @unlink($old);
            }
        }
    }

    $file = $dir . '/psu_login_' . sha1($key);
    $handle = fopen($file, 'c+');
    if (!$handle) {
        return 0;
    }
    flock($handle, LOCK_EX);
    $data = json_decode((string) stream_get_contents($handle), true);
    if (!$data || ($data['until'] ?? 0) < $now) {
        $data = ['count' => 0, 'until' => $now + 900];
    }
    if ($action === 'hit') {
        $data['count']++;
    } elseif ($action === 'clear') {
        $data['count'] = 0;
    }
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode($data));
    fclose($handle);
    return (int) $data['count'];
}

function user_payload(array $user): array
{
    $role = strtolower(trim((string) ($user['role'] ?: $user['role_name'])));
    if ($role === 'super administrator' || $role === 'administrator') {
        $role = 'admin';
    }
    return [
        'id' => (int) $user['user_id'],
        'name' => $user['full_name'],
        'email' => $user['email'],
        'role' => $role,
    ];
}

function find_user(PDO $pdo, string $column, $value): ?array
{
    // $column is only ever 'email' or 'user_id' (never user input)
    $stmt = $pdo->prepare(
        "SELECT u.*, r.name AS role_name FROM users u
         LEFT JOIN roles r ON r.role_id = u.role_id
         WHERE u.$column = ? AND u.status = 'active'"
    );
    $stmt->execute([$value]);
    return $stmt->fetch() ?: null;
}

// Use this at the top of every protected endpoint
function require_user(PDO $pdo): array
{
    $user = find_user($pdo, 'user_id', $_SESSION['user_id'] ?? 0);
    if (!$user) {
        send_json(['message' => 'Unauthenticated.'], 401);
    }
    return user_payload($user);
}

if ($method === 'GET' && $path === '/api/auth/csrf') {
    send_json(['csrfToken' => $_SESSION['csrf']]);
}

if ($method === 'POST' && $path === '/api/auth/login') {
    check_csrf_header();
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $email = strtolower(trim((string) ($input['email'] ?? '')));
    $password = (string) ($input['password'] ?? '');

    $ip = api_client_ip($config);
    if (login_attempts("$email|$ip") >= 5 || login_attempts($ip) >= 20) {
        send_json(['message' => 'Too many login attempts. Please try again later.'], 429);
    }

    $user = find_user($pdo, 'email', $email);
    if (!$user || !password_verify($password, (string) $user['password_hash'])) {
        login_attempts("$email|$ip", 'hit');
        login_attempts($ip, 'hit');
        send_json(['message' => 'The email or password is incorrect.'], 422);
    }

    // Clear only the email+IP bucket; never let a valid account reset the per-IP spray cap.
    login_attempts("$email|$ip", 'clear');
    session_regenerate_id(true);
    rotate_csrf_token();
    $_SESSION['user_id'] = $user['user_id'];
    $_SESSION['last_activity'] = time();
    send_json(['user' => user_payload($user), 'csrfToken' => $_SESSION['csrf']]);
}

if ($method === 'GET' && $path === '/api/auth/me') {
    send_json(['user' => require_user($pdo)]);
}

if ($method === 'GET' && $path === '/api/auth/notifications') {
    $userId = require_user($pdo)['id'];
    $stmt = $pdo->prepare('SELECT notification_id, type, message, entity_type, entity_id, is_read, created_at
        FROM notifications WHERE user_id = ? ORDER BY created_at DESC, notification_id DESC LIMIT 20');
    $stmt->execute([$userId]);
    $rows = $stmt->fetchAll();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->execute([$userId]);
    send_json(['data' => $rows, 'unreadCount' => (int) $stmt->fetchColumn()]);
}

if ($method === 'PUT' && preg_match('#^/api/auth/notifications/(\d+)/read$#', $path, $n)) {
    $userId = require_user($pdo)['id'];
    check_csrf_header();
    $stmt = $pdo->prepare('SELECT 1 FROM notifications WHERE notification_id = ? AND user_id = ?');
    $stmt->execute([$n[1], $userId]);
    if (!$stmt->fetch()) {
        send_json(['message' => 'Notification not found.'], 404);
    }
    $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = ?')->execute([$n[1]]);
    send_json(['read' => true]);
}

// My account: name and email
if ($method === 'PUT' && $path === '/api/auth/account') {
    $userId = require_user($pdo)['id'];
    check_csrf_header();
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $fullName = trim((string) ($input['fullName'] ?? ''));
    $email = strtolower(trim((string) ($input['email'] ?? '')));
    $parts = preg_split('/\s+/', $fullName, 2);
    if ($fullName === '' || mb_strlen($parts[0]) > 80 || mb_strlen($parts[1] ?? '') > 80 || mb_strlen($fullName) > 150) {
        send_json(['message' => 'Enter a valid full name.'], 422);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        send_json(['message' => 'Enter a valid email.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = ? AND user_id <> ?');
    $stmt->execute([$email, $userId]);
    if ($stmt->fetch()) {
        send_json(['message' => 'The email has already been taken.'], 422);
    }
    $pdo->prepare('UPDATE users SET full_name = ?, first_name = ?, last_name = ?, email = ? WHERE user_id = ?')
        ->execute([$fullName, $parts[0], $parts[1] ?? '', $email, $userId]);
    send_json(['user' => require_user($pdo)]);
}

if ($method === 'PUT' && $path === '/api/auth/password') {
    $userId = require_user($pdo)['id'];
    check_csrf_header();
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $old = (string) ($input['currentPassword'] ?? '');
    $new = (string) ($input['newPassword'] ?? '');
    $hash = (string) find_user($pdo, 'user_id', $userId)['password_hash'];
    if (!password_verify($old, $hash)) {
        send_json(['message' => 'The current password is incorrect.'], 422);
    }
    if (mb_strlen($new) < 12 || mb_strlen($new) > 1024 || password_verify($new, $hash)) {
        send_json(['message' => 'The new password needs 12+ characters and must be different.'], 422);
    }
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?')
        ->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
    session_regenerate_id(true);
    rotate_csrf_token();
    $_SESSION['last_activity'] = time();
    send_json(['changed' => true, 'csrfToken' => $_SESSION['csrf']]);
}

// First-time setup: only works while there is no active administrator
if (strpos($path, '/api/auth/setup') === 0) {
    $adminExists = fn(): bool => (bool) $pdo->query("SELECT 1 FROM users u JOIN roles r ON r.role_id = u.role_id
        WHERE r.name IN ('Super Administrator', 'Administrator') AND u.status = 'active' LIMIT 1")->fetchColumn();

    if ($method === 'GET' && $path === '/api/auth/setup/status') {
        send_json(['setupRequired' => !$adminExists()]);
    }
    if ($method === 'POST' && $path === '/api/auth/setup') {
        check_csrf_header();
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $fullName = trim((string) ($input['fullName'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $parts = preg_split('/\s+/', $fullName, 2);
        if ($fullName === '' || mb_strlen($fullName) > 150 || mb_strlen($parts[0]) > 80 || mb_strlen($parts[1] ?? '') > 80
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($password) < 12 || mb_strlen($password) > 1024) {
            send_json(['message' => 'Enter a name, a valid email and a password of 12+ characters.'], 422);
        }

        $lockStmt = $pdo->query("SELECT GET_LOCK('psu_api_setup', 10)");
        $locked = (int) $lockStmt->fetchColumn() === 1;
        if (!$locked) {
            send_json(['message' => 'Setup is currently in progress. Please try again.'], 409);
        }
        try {
            if ($adminExists()) {
                send_json(['message' => 'An active administrator already exists.'], 409);
            }
            $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                send_json(['message' => 'The email has already been taken.'], 422);
            }
            $roleId = $pdo->query("SELECT role_id FROM roles WHERE name IN ('Super Administrator', 'Administrator')
                ORDER BY name = 'Administrator' DESC LIMIT 1")->fetchColumn();
            if (!$roleId) {
                send_json(['message' => 'The administrator role is unavailable.'], 422);
            }
            $campusId = $pdo->query('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1')->fetchColumn();
            if (!$campusId) {
                $pdo->exec("INSERT INTO campuses (code, name, is_main, status) VALUES ('MAIN', 'Main Campus', 1, 'active')");
                $campusId = $pdo->lastInsertId();
            }
            $username = substr(strtolower(preg_replace('/[^a-z0-9]+/i', '.', $fullName)), 0, 40) . '.' . bin2hex(random_bytes(3));
            $pdo->prepare('INSERT INTO users (role_id, campus_id, username, first_name, last_name, full_name, email, password_hash, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$roleId, $campusId, $username, $parts[0], $parts[1] ?? '', $fullName, $email,
                    password_hash($password, PASSWORD_DEFAULT), 'active']);
            $userId = $pdo->lastInsertId();
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('psu_api_setup')");
        }

        session_regenerate_id(true);
        rotate_csrf_token();
        $_SESSION['user_id'] = $userId;
        $_SESSION['last_activity'] = time();
        send_json(['user' => user_payload(find_user($pdo, 'user_id', $userId)), 'csrfToken' => $_SESSION['csrf']], 201);
    }
}

if ($method === 'POST' && $path === '/api/auth/logout') {
    require_user($pdo);
    check_csrf_header();
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
    session_regenerate_id(true);
    send_json(['loggedOut' => true, 'csrfToken' => $_SESSION['csrf']]);
}
