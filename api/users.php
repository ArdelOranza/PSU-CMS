<?php
// Users and roles (admin only). Uses require_user() and user_payload() from auth.php

if (!preg_match('#^/api/(users|user-roles)(?:/(\d+))?$#', $path, $m)) {
    return;
}
$id = isset($m[2]) ? (int) $m[2] : null;
$me = require_user($pdo);
if ($me['role'] !== 'admin') {
    send_json(['message' => 'You do not have permission for this action.'], 403);
}
if ($method !== 'GET') {
    check_csrf_header();
}
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$text = fn(string $k): string => trim((string) ($in[$k] ?? ''));
$protected = ['super administrator', 'administrator', 'editor', 'author'];

// ---------- Roles ----------
if ($m[1] === 'user-roles') {
    if ($id) {
        send_json(['message' => 'Not found.'], 404);
    }
    if ($method === 'GET') {
        $rows = $pdo->query('SELECT r.role_id AS roleId, r.name, COUNT(u.user_id) AS userCount
            FROM roles r LEFT JOIN users u ON u.role_id = r.role_id
            GROUP BY r.role_id, r.name ORDER BY r.name')->fetchAll();
        foreach ($rows as &$row) {
            $row['userCount'] = (int) $row['userCount'];
            $row['canRename'] = !in_array(strtolower($row['name']), $protected, true);
        }
        send_json($rows);
    }
    if ($method === 'PUT') {
        $newName = $text('name');
        if ($newName === '' || mb_strlen($newName) > 50) {
            send_json(['message' => 'Role name is required (50 max).'], 422);
        }
        $stmt = $pdo->prepare('SELECT role_id, name FROM roles WHERE name = ?');
        $stmt->execute([$text('currentName')]);
        $role = $stmt->fetch();
        if (!$role) {
            send_json(['message' => 'The role no longer exists.'], 404);
        }
        // also block renaming a custom role INTO a built-in admin name
        if (in_array(strtolower($role['name']), $protected, true)) {
            send_json(['message' => 'Built-in roles cannot be renamed.'], 422);
        }
        if (in_array(strtolower($newName), array_merge($protected, ['admin']), true)) {
            send_json(['message' => 'That role name is reserved.'], 422);
        }
        $stmt = $pdo->prepare('SELECT 1 FROM roles WHERE name = ? AND role_id <> ?');
        $stmt->execute([$newName, $role['role_id']]);
        if ($stmt->fetch()) {
            send_json(['message' => 'A role with this name already exists.'], 422);
        }
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE roles SET name = ? WHERE role_id = ?')->execute([$newName, $role['role_id']]);
        $pdo->prepare('UPDATE users SET role = NULL WHERE role_id = ?')->execute([$role['role_id']]);
        $pdo->commit();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role_id = ?');
        $stmt->execute([$role['role_id']]);
        send_json(['name' => $newName, 'userCount' => (int) $stmt->fetchColumn()]);
    }
    send_json(['message' => 'Not found.'], 404);
}

// ---------- Users ----------
// Never select password_hash here
$select = 'SELECT u.user_id AS id, u.full_name AS fullName, u.email, u.role_id AS roleId, r.name AS role, u.status
    FROM users u LEFT JOIN roles r ON r.role_id = u.role_id';

$find = function (int $findId) use ($pdo, $select): array {
    $stmt = $pdo->prepare("$select WHERE u.user_id = ?");
    $stmt->execute([$findId]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'User not found.'], 404);
    }
    return $row;
};

// true if this user is the only active administrator left
$isLastAdmin = function (int $userId) use ($pdo): bool {
    $rows = $pdo->query("SELECT u.*, r.name AS role_name FROM users u
        LEFT JOIN roles r ON r.role_id = u.role_id WHERE u.status = 'active' FOR UPDATE")->fetchAll();
    $admins = [];
    foreach ($rows as $row) {
        if (user_payload($row)['role'] === 'admin') {
            $admins[] = (int) $row['user_id'];
        }
    }
    return count($admins) <= 1 && in_array($userId, $admins, true);
};

if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(u.full_name LIKE ? OR u.email LIKE ? OR r.name LIKE ? OR u.role LIKE ?)';
        $params = array_fill(0, 4, '%' . addcslashes($q, '%_\\') . '%');
    }
    foreach (['roleId' => 'u.role_id', 'status' => 'u.status'] as $k => $column) {
        if (!empty($_GET[$k])) {
            $where[] = "$column = ?";
            $params[] = (string) $_GET[$k];
        }
    }
    $stmt = $pdo->prepare($select . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY u.full_name, u.user_id LIMIT 100');
    $stmt->execute($params);
    send_json($stmt->fetchAll());
}

if ($method === 'GET') {
    send_json($find($id));
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    if ($id) {
        $find($id);
    }
    $fullName = $text('fullName');
    $email = strtolower($text('email'));
    $roleId = (int) $text('roleId');
    $status = $text('status');
    $password = (string) ($in['password'] ?? '');
    $parts = preg_split('/\s+/', $fullName, 2);

    if ($fullName === '' || mb_strlen($fullName) > 150 || mb_strlen($parts[0]) > 80 || mb_strlen($parts[1] ?? '') > 80) {
        send_json(['message' => 'Enter a full name (150 max, 80 for first and last).'], 422);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150) {
        send_json(['message' => 'Enter a valid email.'], 422);
    }
    if (!in_array($status, ['active', 'inactive'], true)) {
        send_json(['message' => 'Select a valid status.'], 422);
    }
    if ((!$id || $password !== '') && (mb_strlen($password) < 12 || mb_strlen($password) > 1024)) {
        send_json(['message' => 'Password must be at least 12 characters.'], 422);
    }
    $stmt = $pdo->prepare('SELECT name FROM roles WHERE role_id = ?');
    $stmt->execute([$roleId]);
    $roleName = $stmt->fetchColumn();
    if ($roleName === false) {
        send_json(['message' => 'Select a valid role.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM users WHERE email = ? AND user_id <> ?');
    $stmt->execute([$email, $id ?? 0]);
    if ($stmt->fetch()) {
        send_json(['message' => 'The email has already been taken.'], 422);
    }
    $campusId = $pdo->query('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1')->fetchColumn();
    if (!$campusId) {
        send_json(['message' => 'A campus is required for users.'], 422);
    }

    $values = [
        'full_name' => $fullName,
        'first_name' => $parts[0],
        'last_name' => $parts[1] ?? '',
        'campus_id' => $campusId,
        'role_id' => $roleId,
        'role' => null,
        'email' => $email,
        'status' => $status,
        'updated_at' => date('Y-m-d H:i:s'),
    ];
    if ($password !== '') {
        $values['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
    }

    if (!$id) {
        $base = substr(strtolower(preg_replace('/[^a-z0-9]+/i', '.', $fullName)), 0, 40);
        $username = $base;
        $check = $pdo->prepare('SELECT 1 FROM users WHERE username = ?');
        for ($n = 2; $check->execute([$username]) && $check->fetch(); $n++) {
            $username = $base . $n;
        }
        $values['username'] = $username;
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO users ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $pdo->beginTransaction();
        $staysAdmin = $status === 'active'
            && in_array(strtolower(trim($roleName)), ['admin', 'administrator', 'super administrator'], true);
        if (!$staysAdmin && $isLastAdmin($id)) {
            $pdo->rollBack();
            send_json(['message' => 'The final active administrator cannot be deactivated or demoted.'], 422);
        }
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE users SET $set WHERE user_id = ?")->execute([...array_values($values), $id]);
        $pdo->commit();
        $newId = $id;
    }
    send_json($find($newId), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    $find($id);
    if ($me['id'] === $id) {
        send_json(['message' => 'You cannot delete the currently signed-in account.'], 422);
    }
    $pdo->beginTransaction();
    if ($isLastAdmin($id)) {
        $pdo->rollBack();
        send_json(['message' => 'The final active administrator cannot be deleted.'], 422);
    }
    try {
        $pdo->prepare('DELETE FROM users WHERE user_id = ?')->execute([$id]);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        send_json(['message' => 'This user has created content. Set the account to inactive instead.'], 409);
    }
    send_json(['deleted' => true]);
}
