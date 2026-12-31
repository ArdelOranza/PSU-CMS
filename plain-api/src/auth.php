<?php
declare(strict_types=1);

const ADMIN_ROLE_NAMES = "('Super Administrator', 'Administrator')";

function me(array $user): array
{
    return [
        'id' => (int) $user['user_id'],
        'name' => $user['full_name'],
        'email' => $user['email'],
        'role' => $user['role'],
    ];
}

function hasActiveAdmin(): bool
{
    return (bool) value(
        "SELECT 1 FROM users u JOIN roles r ON r.role_id = u.role_id
         WHERE r.name IN " . ADMIN_ROLE_NAMES . " AND u.status = 'active' LIMIT 1"
    );
}

/** Validate fullName and email; returns [name, email, errors]. */
function profileFields(int $ignoreUserId = 0): array
{
    $name = field('fullName');
    $email = strtolower(field('email'));
    $errors = [];
    if ($name === '' || mb_strlen($name) > 150) {
        $errors['fullName'] = 'Enter a full name of up to 150 characters.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        $errors['email'] = 'Enter a valid email address.';
    } elseif (value('SELECT 1 FROM users WHERE email = ? AND user_id <> ?', [$email, $ignoreUserId])) {
        $errors['email'] = 'The email has already been taken.';
    }
    return [$name, $email, $errors];
}

function validNewPassword(string $password): bool
{
    // bcrypt only uses the first 72 bytes, the same as under Laravel.
    return mb_strlen($password) >= 12 && mb_strlen($password) <= 1024 && !str_contains($password, "\0");
}

function hashPassword(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

function csrfToken(): never
{
    respond(['csrfToken' => $_SESSION['csrf']]);
}

function setupStatus(): never
{
    respond(['setupRequired' => !hasActiveAdmin()]);
}

function setupInitial(): never
{
    if (!setupAllowed($_SERVER)) {
        fail(403, 'First-time setup only works on the server itself, at a localhost address.');
    }
    if (hasActiveAdmin()) {
        fail(409, 'An active administrator already exists.');
    }
    [$name, $email, $errors] = profileFields();
    $password = field('password', false);
    if (!validNewPassword($password)) {
        $errors['password'] = 'The password must be 12 to 1024 characters.';
    }
    if ($errors) {
        invalid($errors);
    }

    $roleId = value('SELECT role_id FROM roles WHERE name IN ' . ADMIN_ROLE_NAMES
        . " ORDER BY CASE WHEN name = 'Administrator' THEN 0 ELSE 1 END LIMIT 1");
    if (!$roleId) {
        fail(422, 'The administrator role is unavailable.');
    }

    db()->beginTransaction();
    $campusId = value('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1');
    if (!$campusId) {
        query("INSERT INTO campuses (code, name, is_main, status, created_at, updated_at)
               VALUES ('MAIN', 'Main Campus', 1, 'active', ?, ?)", [now(), now()]);
        $campusId = db()->lastInsertId();
    }

    $base = substr(strtolower((string) preg_replace('/[^a-z0-9]+/i', '.', $name)), 0, 45) ?: 'admin';
    $username = $base;
    for ($suffix = 2; value('SELECT 1 FROM users WHERE username = ?', [$username]); $suffix++) {
        $username = $base . $suffix;
    }

    $parts = preg_split('/\s+/', $name, 2);
    query(
        "INSERT INTO users (role_id, campus_id, username, first_name, last_name, full_name, email,
                            password_hash, status, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)",
        [$roleId, $campusId, $username, mb_substr($parts[0], 0, 80), mb_substr($parts[1] ?? '', 0, 80),
         $name, $email, hashPassword($password), now(), now()]
    );
    $userId = db()->lastInsertId();
    db()->commit();

    $user = findUser('u.user_id = ?', [$userId]);
    signIn($user);
    respond(['user' => me($user), 'csrfToken' => $_SESSION['csrf']], 201);
}

function login(): never
{
    $email = strtolower(field('email'));
    $password = field('password', false);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || strlen($password) > 1024
        || str_contains($password, "\0")) {
        invalid(['email' => 'The email or password is incorrect.']);
    }

    $ip = clientAddress($_SERVER, config()['trusted_proxies'] ?? []);
    $key = "login:$email|$ip";
    $ipKey = "login-ip:$ip";
    if (throttle($key, 'read') >= 5 || throttle($ipKey, 'read') >= 20) {
        invalid(['email' => 'Too many login attempts. Please try again later.']);
    }

    $user = findUser("u.email = ? AND u.status = 'active'", [$email]);
    if (!$user || !password_verify($password, $user['password_hash'])) {
        throttle($key, 'hit');
        throttle($ipKey, 'hit');
        invalid(['email' => 'The email or password is incorrect.']);
    }

    // The address count stays, so signing in to one account does not reset guesses at others.
    throttle($key, 'clear');
    signIn($user);
    respond(['user' => me($user), 'csrfToken' => $_SESSION['csrf']]);
}

function logout(): never
{
    $_SESSION = ['seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
    session_regenerate_id(true);
    respond(['loggedOut' => true, 'csrfToken' => $_SESSION['csrf']]);
}

function notifications(array $user): never
{
    respond([
        'data' => query(
            'SELECT notification_id, type, message, entity_type, entity_id, is_read, created_at
             FROM notifications WHERE user_id = ?
             ORDER BY created_at DESC, notification_id DESC LIMIT 20',
            [$user['user_id']]
        )->fetchAll(),
        'unreadCount' => (int) value(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0',
            [$user['user_id']]
        ),
    ]);
}

function markNotificationRead(array $user, int $id): never
{
    $params = [$id, $user['user_id']];
    if (!value('SELECT 1 FROM notifications WHERE notification_id = ? AND user_id = ?', $params)) {
        fail(404, 'Notification not found.');
    }
    query('UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?', $params);
    respond(['read' => true]);
}

function updateAccount(array $user): never
{
    [$name, $email, $errors] = profileFields((int) $user['user_id']);
    if ($errors) {
        invalid($errors);
    }
    $parts = preg_split('/\s+/', $name, 2);
    query(
        'UPDATE users SET full_name = ?, first_name = ?, last_name = ?, email = ?, updated_at = ?
         WHERE user_id = ?',
        [$name, mb_substr($parts[0], 0, 80), mb_substr($parts[1] ?? '', 0, 80), $email, now(), $user['user_id']]
    );
    respond(['user' => me(findUser('u.user_id = ?', [$user['user_id']]))]);
}

function changePassword(array $user): never
{
    $current = field('currentPassword', false);
    $new = field('newPassword', false);
    if ($current === '' || str_contains($current, "\0") || !password_verify($current, $user['password_hash'])) {
        invalid(['currentPassword' => 'The current password is incorrect.']);
    }
    if (!validNewPassword($new)) {
        invalid(['newPassword' => 'The password must be 12 to 1024 characters.']);
    }
    if (password_verify($new, $user['password_hash'])) {
        invalid(['newPassword' => 'Choose a password different from the current password.']);
    }
    $hash = hashPassword($new);
    query('UPDATE users SET password_hash = ?, updated_at = ? WHERE user_id = ?', [$hash, now(), $user['user_id']]);
    signIn(['user_id' => $user['user_id'], 'password_hash' => $hash]);
    respond(['changed' => true, 'csrfToken' => $_SESSION['csrf']]);
}
