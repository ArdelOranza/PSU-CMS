<?php
// Campuses: list, add, edit, delete

if (!preg_match('#^/api/campuses(?:/(\d+))?$#', $path, $m)) {
    return;
}
$id = isset($m[1]) ? (int) $m[1] : null;
$user = require_user($pdo);
if (!in_array($user['role'], ['admin', 'editor', 'author'], true)) {
    send_json(['message' => 'You do not have permission for this action.'], 403);
}
if ($method !== 'GET') {
    check_csrf_header();
}
block_author_write($user);

$select = 'SELECT campus_id AS id, name, code, address, status,
    (SELECT COUNT(*) FROM news WHERE news.campus_id = campuses.campus_id) AS newsCount,
    (SELECT COUNT(*) FROM announcements WHERE announcements.campus_id = campuses.campus_id) AS announcementCount
    FROM campuses';

if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(name LIKE ? OR code LIKE ? OR address LIKE ?)';
        $params = array_fill(0, 3, '%' . addcslashes($q, '%_\\') . '%');
    }
    if (!empty($_GET['status'])) {
        $where[] = 'status = ?';
        $params[] = (string) $_GET['status'];
    }
    $stmt = $pdo->prepare($select . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY name, campus_id LIMIT 100');
    $stmt->execute($params);
    send_json($stmt->fetchAll());
}

if ($id) {
    $stmt = $pdo->prepare('SELECT 1 FROM campuses WHERE campus_id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        send_json(['message' => 'Campus not found.'], 404);
    }
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $name = trim((string) ($in['name'] ?? ''));
    $code = trim((string) ($in['code'] ?? ''));
    $address = trim((string) ($in['address'] ?? '')) ?: null;
    $status = (string) ($in['status'] ?? '');
    if ($code === '') {
        $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 8)) ?: 'CAMPUS';
    }
    if ($name === '' || mb_strlen($name) > 150 || mb_strlen($code) > 20 || mb_strlen((string) $address) > 255
        || !in_array($status, ['active', 'inactive'], true)) {
        send_json(['message' => 'Check the name, code (20 max), address and status.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM campuses WHERE (name = ? OR code = ?) AND campus_id <> ?');
    $stmt->execute([$name, $code, $id ?? 0]);
    if ($stmt->fetch()) {
        send_json(['message' => 'The campus name or code has already been taken.'], 422);
    }
    if ($id) {
        $pdo->prepare('UPDATE campuses SET name = ?, code = ?, address = ?, status = ?, updated_at = NOW() WHERE campus_id = ?')
            ->execute([$name, $code, $address, $status, $id]);
        $newId = $id;
    } else {
        $pdo->prepare('INSERT INTO campuses (name, code, address, status) VALUES (?, ?, ?, ?)')
            ->execute([$name, $code, $address, $status]);
        $newId = (int) $pdo->lastInsertId();
    }
    $stmt = $pdo->prepare("$select WHERE campus_id = ?");
    $stmt->execute([$newId]);
    send_json($stmt->fetch(), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    // Do not delete a campus that any table still uses
    $tables = $pdo->query(
        "SELECT TABLE_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'campus_id' AND TABLE_NAME <> 'campuses'"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $stmt = $pdo->prepare("SELECT 1 FROM `$table` WHERE campus_id = ? LIMIT 1");
        $stmt->execute([$id]);
        if ($stmt->fetch()) {
            send_json(['message' => 'This campus is in use. Reassign or remove its related records before deleting it.'], 409);
        }
    }
    $pdo->prepare('DELETE FROM campuses WHERE campus_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
