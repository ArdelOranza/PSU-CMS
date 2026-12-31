<?php
// Faculty and staff (admin + public). Uses save_image() from events.php

if (!preg_match('#^/api/(public/)?faculty(?:/(\d+))?$#', $path, $m)) {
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
    block_author_write($user);
}

$select = 'SELECT f.faculty_id AS id, f.first_name AS firstName, f.middle_name AS middleName, f.last_name AS lastName,
    f.position, f.campus_id AS campusId, f.department_id AS departmentId, d.name AS department,
    d.college_id AS collegeId, c.name AS college, cp.name AS campus, f.email, f.contact_number AS contactNumber,
    f.educational_background AS education, f.biography, f.biography AS summary, f.status,
    f.photo_media_id AS photoMediaId
    FROM faculty_staff f
    LEFT JOIN departments d ON d.department_id = f.department_id
    LEFT JOIN colleges c ON c.college_id = d.college_id
    LEFT JOIN campuses cp ON cp.campus_id = f.campus_id';

$format = function (array $row): array {
    $row['name'] = implode(' ', array_filter(
        [trim((string) $row['firstName']), trim((string) $row['middleName']), trim((string) $row['lastName'])],
        'strlen'
    ));
    $row['photoUrl'] = image_url($row['photoMediaId']);
    return $row;
};

$find = function (int $findId) use ($pdo, $select, $format): array {
    $stmt = $pdo->prepare("$select WHERE f.faculty_id = ?");
    $stmt->execute([$findId]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Record not found.'], 404);
    }
    return $format($row);
};

// LIST: every word typed must match something
if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    $search = ['f.first_name', 'f.middle_name', 'f.last_name', 'f.position', 'f.email', 'f.biography', 'd.name', 'c.name'];
    foreach (preg_split('/\s+/', trim((string) ($_GET['q'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $word) {
        $where[] = '(' . implode(' LIKE ? OR ', $search) . ' LIKE ?)';
        array_push($params, ...array_fill(0, count($search), '%' . addcslashes($word, '%_\\') . '%'));
    }
    foreach (['college' => 'd.college_id', 'department' => 'f.department_id', 'status' => 'f.status'] as $k => $column) {
        if (!empty($_GET[$k])) {
            $where[] = "$column = ?";
            $params[] = (string) $_GET[$k];
        }
    }
    if ($public) {
        $where[] = "f.status = 'active'";
    }
    $stmt = $pdo->prepare($select . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY f.last_name, f.faculty_id LIMIT 100');
    $stmt->execute($params);
    send_json(array_map($format, $stmt->fetchAll()));
}

$current = $id ? $find($id) : null;
if ($public && $current && $current['status'] !== 'active') {
    send_json(['message' => 'Record not found.'], 404);
}

if ($method === 'GET') {
    send_json($current);
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 8 * 1024 * 1024) {
        send_json(['message' => 'The request is too large.'], 413);
    }
    $in = json_decode($raw, true) ?: [];
    $text = fn(string $k): string => trim((string) ($in[$k] ?? ''));

    $limits = ['firstName' => 80, 'middleName' => 80, 'lastName' => 80, 'position' => 150, 'email' => 150,
        'contactNumber' => 30, 'education' => 5000, 'biography' => 10000];
    foreach ($limits as $field => $max) {
        if (mb_strlen($text($field)) > $max) {
            send_json(['message' => "$field is too long ($max characters max)."], 422);
        }
    }
    $status = $text('status') ?: ($current['status'] ?? 'active');
    if ($text('firstName') === '' || $text('lastName') === '' || $text('position') === ''
        || !in_array($status, ['active', 'inactive'], true)) {
        send_json(['message' => 'First name, last name, position and a valid status are required.'], 422);
    }
    $email = $text('email') ?: null;
    if ($email) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            send_json(['message' => 'Enter a valid email.'], 422);
        }
        $stmt = $pdo->prepare('SELECT 1 FROM faculty_staff WHERE email = ? AND faculty_id <> ?');
        $stmt->execute([$email, $id ?? 0]);
        if ($stmt->fetch()) {
            send_json(['message' => 'The email has already been taken.'], 422);
        }
    }

    // Campus must exist and match the department's campus
    $campusId = (int) $text('campusId') ?: null;
    $departmentId = (int) $text('departmentId') ?: null;
    $departmentCampus = null;
    if ($departmentId) {
        $stmt = $pdo->prepare('SELECT campus_id FROM departments WHERE department_id = ?');
        $stmt->execute([$departmentId]);
        $departmentCampus = $stmt->fetchColumn();
        if ($departmentCampus === false) {
            send_json(['message' => 'Select a valid department.'], 422);
        }
    }
    if ($campusId) {
        $stmt = $pdo->prepare('SELECT 1 FROM campuses WHERE campus_id = ?');
        $stmt->execute([$campusId]);
        if (!$stmt->fetch()) {
            send_json(['message' => 'Select a valid campus.'], 422);
        }
        if ($departmentCampus && $campusId !== (int) $departmentCampus) {
            send_json(['message' => 'The selected department belongs to a different campus.'], 422);
        }
    }
    $campusId = $campusId ?: ($departmentCampus ?: ($current['campusId'] ?? null))
        ?: $pdo->query('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1')->fetchColumn();
    if (!$campusId) {
        send_json(['message' => 'A campus is required.'], 422);
    }

    // Photo: new upload wins, else use photoMediaId (null removes it)
    $photo = array_key_exists('photoMediaId', $in) ? ($in['photoMediaId'] ?: null) : ($current['photoMediaId'] ?? null);
    if (!empty($in['photoData'])) {
        $photo = save_image($pdo, (string) $in['photoData'], $user['id']);
    } elseif ($photo) {
        $stmt = $pdo->prepare('SELECT 1 FROM media WHERE media_id = ?');
        $stmt->execute([(int) $photo]);
        if (!$stmt->fetch()) {
            send_json(['message' => 'Select a valid profile image.'], 422);
        }
    }

    $values = [
        'first_name' => $text('firstName'),
        'middle_name' => $text('middleName') ?: null,
        'last_name' => $text('lastName'),
        'position' => $text('position'),
        'campus_id' => $campusId,
        'department_id' => $departmentId,
        'photo_media_id' => $photo,
        'email' => $email,
        'contact_number' => $text('contactNumber') ?: null,
        'educational_background' => $text('education') ?: null,
        'biography' => $text('biography') ?: null,
        'status' => $status,
        'updated_at' => date('Y-m-d H:i:s'),
    ];
    if (!$id) {
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO faculty_staff ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE faculty_staff SET $set WHERE faculty_id = ?")->execute([...array_values($values), $id]);
        $newId = $id;
    }
    send_json($find($newId), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    $stmt = $pdo->prepare('SELECT 1 FROM departments WHERE head_faculty_id = ?');
    $stmt->execute([$id]);
    if ($stmt->fetch()) {
        send_json(['message' => 'Remove this person as a department head before deleting the record.'], 409);
    }
    $pdo->prepare('DELETE FROM faculty_staff WHERE faculty_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
