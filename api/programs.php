<?php
// Academic programs. Uses clean_html() from events.php

if (!preg_match('#^/api/(public/)?programs(?:/(\d+))?$#', $path, $m)) {
    return;
}
$public = !empty($m[1]);
$id = isset($m[2]) ? (int) $m[2] : null;
if ($public && $method !== 'GET') {
    send_json(['message' => 'Not found.'], 404);
}
if (!$public) {
    $user = require_user($pdo);
    if (!in_array($user['role'], ['admin', 'editor', 'author'], true)) {
        send_json(['message' => 'You do not have permission for this action.'], 403);
    }
    if ($method !== 'GET') {
        check_csrf_header();
    }
}

$select = 'SELECT p.program_id AS id, p.name, p.slug, p.code, p.degree_level AS degreeLevel,
    p.college_id AS collegeId, c.name AS collegeName, c.code AS collegeCode,
    p.department_id AS departmentId, d.name AS departmentName, p.description, p.status
    FROM programs p
    JOIN colleges c ON c.college_id = p.college_id
    JOIN departments d ON d.department_id = p.department_id';

$publicScope = $public ? "p.status = 'active' AND c.status = 'active' AND d.status = 'active'" : '';

$find = function (int $findId) use ($pdo, $select, $publicScope): array {
    $sql = "$select WHERE p.program_id = ?" . ($publicScope !== '' ? " AND $publicScope" : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$findId]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Program not found.'], 404);
    }
    return $row;
};

if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    if ($publicScope !== '') {
        $where[] = $publicScope;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $search = ['p.name', 'p.code', 'p.degree_level', 'c.name', 'c.code', 'd.name', 'p.description'];
        $where[] = '(' . implode(' LIKE ? OR ', $search) . ' LIKE ?)';
        $params = array_fill(0, count($search), '%' . addcslashes($q, '%_\\') . '%');
    }
    $filters = ['college' => 'p.college_id', 'department' => 'p.department_id', 'level' => 'p.degree_level'];
    if (!$public) {
        $filters['status'] = 'p.status';
    }
    foreach ($filters as $k => $column) {
        if (!empty($_GET[$k])) {
            $where[] = "$column = ?";
            $params[] = (string) $_GET[$k];
        }
    }
    $stmt = $pdo->prepare($select . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY p.name, p.program_id LIMIT 100');
    $stmt->execute($params);
    send_json($stmt->fetchAll());
}

if ($id) {
    $current = $find($id);
}

if ($method === 'GET') {
    send_json($current);
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $text = fn(string $k): string => trim((string) ($in[$k] ?? ''));
    $name = $text('name');
    $code = $text('code');
    $level = $text('degreeLevel');
    $status = $text('status');
    $description = clean_html($text('description'));

    if ($name === '' || mb_strlen($name) > 150 || !preg_match('/^[A-Za-z0-9 .-]{1,20}$/', $code)
        || $level === '' || mb_strlen($level) > 30 || mb_strlen($description) > 255
        || !in_array($status, ['active', 'inactive'], true)) {
        send_json(['message' => 'Check the name (150), code (20), degree level (30), description (255) and status.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM departments WHERE department_id = ? AND college_id = ?');
    $stmt->execute([(int) $text('departmentId'), (int) $text('collegeId')]);
    if (!$stmt->fetch()) {
        send_json(['message' => 'Choose a department in the selected college.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM programs WHERE code = ? AND program_id <> ?');
    $stmt->execute([$code, $id ?? 0]);
    if ($stmt->fetch()) {
        send_json(['message' => 'The code has already been taken.'], 422);
    }

    $values = [
        'name' => $name,
        'code' => $code,
        'degree_level' => $level,
        'college_id' => (int) $text('collegeId'),
        'department_id' => (int) $text('departmentId'),
        'description' => $description,
        'status' => $status,
        'updated_at' => date('Y-m-d H:i:s'),
    ];
    if (!$id) {
        $slug = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-'), 0, 180) ?: 'program';
        $stmt = $pdo->prepare('SELECT 1 FROM programs WHERE slug = ?');
        $stmt->execute([$slug]);
        if ($stmt->fetch()) {
            $slug .= '-' . bin2hex(random_bytes(4));
        }
        $values += ['slug' => $slug, 'created_by' => $user['id']];
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO programs ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE programs SET $set WHERE program_id = ?")->execute([...array_values($values), $id]);
        $newId = $id;
    }
    send_json($find($newId), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    $pdo->prepare('DELETE FROM programs WHERE program_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
