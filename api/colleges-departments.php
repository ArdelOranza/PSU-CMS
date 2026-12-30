<?php
// Colleges and departments. Uses save_image() and clean_html() from events.php

if (!preg_match('#^/api/(public/)?(colleges|departments)(?:/(\d+))?$#', $path, $m)) {
    return;
}
$public = !empty($m[1]);
$isCollege = $m[2] === 'colleges';
$id = isset($m[3]) ? (int) $m[3] : null;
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

$table = $isCollege ? 'colleges' : 'departments';
$key = $isCollege ? 'college_id' : 'department_id';

if ($isCollege) {
    $activeChild = $public ? " AND d.status = 'active'" : '';
    $activeProg = $public ? " AND p.status = 'active'" : '';
    $select = "SELECT t.college_id AS id, t.name, t.slug, t.code, t.description, t.dean_name AS deanName,
        t.email AS contactEmail, t.logo_media_id, t.status,
        (SELECT COUNT(*) FROM departments d WHERE d.college_id = t.college_id$activeChild) AS departmentCount,
        (SELECT COUNT(*) FROM programs p WHERE p.college_id = t.college_id$activeProg) AS programCount
        FROM colleges t";
    $search = ['t.name', 't.code', 't.dean_name', 't.email', 't.description'];
    $order = ' ORDER BY t.name, t.college_id';
} else {
    $activeProg = $public ? " AND p.status = 'active'" : '';
    $head = "TRIM(CONCAT(COALESCE(f.first_name, ''), ' ', COALESCE(f.middle_name, ''), ' ', COALESCE(f.last_name, '')))";
    $select = "SELECT t.department_id AS id, t.name, t.slug, t.code, t.college_id AS collegeId,
        c.name AS collegeName, c.code AS collegeCode, t.head_faculty_id AS headId, $head AS headName,
        t.description, t.status,
        (SELECT COUNT(*) FROM programs p WHERE p.department_id = t.department_id$activeProg) AS programCount
        FROM departments t
        JOIN colleges c ON c.college_id = t.college_id
        LEFT JOIN faculty_staff f ON f.faculty_id = t.head_faculty_id";
    $search = ['t.name', 't.code', 't.description', 'c.name', 'c.code', $head];
    $order = ' ORDER BY c.name, t.name, t.department_id';
}

// Turns a database row into what the UI expects
$format = function (array $row) use ($isCollege): array {
    if ($isCollege) {
        $row['image'] = $row['logo_media_id']
            ? api_base_url() . 'public/media/' . $row['logo_media_id']
            : '';
        unset($row['logo_media_id']);
        foreach (['description', 'deanName', 'contactEmail'] as $field) {
            $row[$field] = $row[$field] ?? '';
        }
    }
    return $row;
};

$publicScope = $public
    ? ($isCollege ? "t.status = 'active'" : "t.status = 'active' AND c.status = 'active'")
    : '';

$find = function (int $findId) use ($pdo, $select, $key, $publicScope): array {
    $sql = "$select WHERE t.$key = ?" . ($publicScope !== '' ? " AND $publicScope" : '');
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$findId]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Record not found.'], 404);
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
        $where[] = '(' . implode(' LIKE ? OR ', $search) . ' LIKE ?)';
        $params = array_fill(0, count($search), '%' . addcslashes($q, '%_\\') . '%');
    }
    if (!$public && !empty($_GET['status'])) {
        $where[] = 't.status = ?';
        $params[] = (string) $_GET['status'];
    }
    if (!$isCollege && !empty($_GET['college'])) {
        $where[] = 't.college_id = ?';
        $params[] = (int) $_GET['college'];
    }
    $stmt = $pdo->prepare($select . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . $order . ' LIMIT 100');
    $stmt->execute($params);
    send_json(array_map($format, $stmt->fetchAll()));
}

$current = $id ? $find($id) : null;

if ($method === 'GET') {
    send_json($format($current));
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $text = fn(string $k): string => trim((string) ($in[$k] ?? ''));
    $name = $text('name');
    $code = strtoupper($text('code'));
    $status = $text('status');
    $description = clean_html($text('description'));

    if ($name === '' || mb_strlen($name) > 150 || !preg_match('/^[A-Z0-9-]{1,20}$/', $code)
        || !in_array($status, ['active', 'inactive'], true)
        || mb_strlen($description) > ($isCollege ? 20000 : 255)) {
        send_json(['message' => 'Check the name (150), code (20, letters/numbers/-), status and description length.'], 422);
    }
    $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE code = ? AND $key <> ?");
    $stmt->execute([$code, $id ?? 0]);
    if ($stmt->fetch()) {
        send_json(['message' => 'The code has already been taken.'], 422);
    }

    $firstCampus = $pdo->query('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1')->fetchColumn();
    $values = ['name' => $name, 'code' => $code, 'description' => $description, 'status' => $status,
        'updated_at' => date('Y-m-d H:i:s')];

    if ($isCollege) {
        $email = $text('contactEmail');
        if (($email && !filter_var($email, FILTER_VALIDATE_EMAIL)) || mb_strlen($text('deanName')) > 150) {
            send_json(['message' => 'Check the email and dean name.'], 422);
        }
        $logo = null;
        if ($id) {
            $stmt = $pdo->prepare('SELECT logo_media_id FROM colleges WHERE college_id = ?');
            $stmt->execute([$id]);
            $logo = $stmt->fetchColumn() ?: null;
        }
        $image = $in['image'] ?? null;
        if ($image === '') {
            $logo = null;
        } elseif (is_string($image) && strpos($image, 'data:') === 0) {
            $logo = save_image($pdo, $image, $user['id']);
        }
        $values += ['campus_id' => $firstCampus, 'dean_name' => $text('deanName') ?: null,
            'email' => $email ?: null, 'logo_media_id' => $logo];
    } else {
        $stmt = $pdo->prepare('SELECT campus_id FROM colleges WHERE college_id = ?');
        $stmt->execute([(int) $text('collegeId')]);
        $campus = $stmt->fetchColumn();
        if ($campus === false) {
            send_json(['message' => 'Select a valid college.'], 422);
        }
        $headId = (int) $text('headFacultyId') ?: null;
        if ($headId) {
            $stmt = $pdo->prepare('SELECT 1 FROM faculty_staff WHERE faculty_id = ?');
            $stmt->execute([$headId]);
            if (!$stmt->fetch()) {
                send_json(['message' => 'Select a valid department head.'], 422);
            }
        }
        $values += ['college_id' => (int) $text('collegeId'), 'campus_id' => $campus ?: $firstCampus,
            'head_faculty_id' => $headId];
    }

    if (!$id) {
        $slug = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-'), 0, 180) ?: 'item';
        $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE slug = ?");
        $stmt->execute([$slug]);
        if ($stmt->fetch()) {
            $slug .= '-' . bin2hex(random_bytes(4));
        }
        $values += ['slug' => $slug, 'created_by' => $user['id']];
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO $table ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE $table SET $set WHERE $key = ?")->execute([...array_values($values), $id]);
        // programs follow their department to the new college
        if (!$isCollege && (int) $current['collegeId'] !== $values['college_id']) {
            $pdo->prepare('UPDATE programs SET college_id = ? WHERE department_id = ?')
                ->execute([$values['college_id'], $id]);
        }
        $newId = $id;
    }
    send_json($format($find($newId)), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    if ($current['programCount'] > 0 || ($isCollege && $current['departmentCount'] > 0)) {
        send_json(['message' => 'Move or delete the departments and programs under this first.'], 409);
    }
    $pdo->prepare("DELETE FROM $table WHERE $key = ?")->execute([$id]);
    send_json(['deleted' => true]);
}
