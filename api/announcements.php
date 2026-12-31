<?php
// Announcements (admin + public). Uses shared helpers loaded by index.php

function find_announcement(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(ANN_SQL . ' WHERE a.announcement_id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Announcement not found.'], 404);
    }
    return $row;
}

if ($method === 'GET' && $path === '/api/public/announcements') {
    $stmt = $pdo->prepare(ANN_SQL . " WHERE a.status = 'published'
        AND (a.published_at IS NULL OR DATE(a.published_at) <= ?)
        AND (a.expires_at IS NULL OR DATE(a.expires_at) >= ?)
        ORDER BY a.published_at DESC, a.announcement_id DESC LIMIT 100");
    $stmt->execute([date('Y-m-d'), date('Y-m-d')]);
    send_json(array_map(fn($row) => announcement_json($row, true), $stmt->fetchAll()));
}

if (!preg_match('#^/api/announcements(?:/(\d+))?$#', $path, $m)) {
    return;
}
$id = isset($m[1]) ? (int) $m[1] : null;
$user = require_user($pdo);
require_role($user, $method === 'DELETE' ? ['admin', 'editor'] : ['admin', 'editor', 'author']);
if ($method !== 'GET') {
    check_csrf_header();
}

if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(a.title LIKE ? OR a.content LIKE ? OR u.full_name LIKE ? OR c.name LIKE ? OR ac.name LIKE ?)';
        $params = array_fill(0, 5, '%' . addcslashes($q, '%_\\') . '%');
    }
    foreach (['category' => 'a.category_id', 'priority' => 'a.priority'] as $key => $column) {
        if (!empty($_GET[$key])) {
            $where[] = "$column = ?";
            $params[] = (string) $_GET[$key];
        }
    }
    $status = (string) ($_GET['status'] ?? '');
    if ($status === 'expired') {
        $where[] = "a.status = 'published' AND a.expires_at < ?";
        $params[] = date('Y-m-d H:i:s');
    } elseif ($status !== '') {
        $where[] = 'a.status = ?';
        $params[] = $status;
    }
    if (!empty($_GET['campus'])) {
        $where[] = '(a.campus_id IS NULL OR a.campus_id = ?)';
        $params[] = (int) $_GET['campus'];
    }
    $date = $_GET['date'] ?? '';
    if ($date === 'year') {
        $where[] = 'YEAR(a.published_at) = ?';
        $params[] = (int) date('Y');
    } elseif (in_array($date, ['7', '30', '90'], true)) {
        $where[] = 'DATE(a.published_at) BETWEEN ? AND ?';
        $params[] = date('Y-m-d', strtotime('-' . ((int) $date - 1) . ' days'));
        $params[] = date('Y-m-d');
    }
    $stmt = $pdo->prepare(ANN_SQL . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY a.published_at DESC, a.announcement_id DESC LIMIT 100');
    $stmt->execute($params);
    send_json(array_map(fn($row) => announcement_json($row), $stmt->fetchAll()));
}

if ($method === 'GET') {
    send_json(announcement_json(find_announcement($pdo, $id)));
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $existing = $id ? find_announcement($pdo, $id) : null;
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 8 * 1024 * 1024) {
        send_json(['message' => 'The request is too large.'], 413);
    }
    $in = json_decode($raw, true) ?: [];
    $text = fn(string $key): string => trim((string) ($in[$key] ?? ''));

    $title = $text('title');
    $categoryId = (int) $text('categoryId');
    $campusId = (int) $text('campusId') ?: null;
    $priority = $text('priority');
    $status = $text('status');
    $published = substr($text('publishedAt'), 0, 10);
    $expires = substr($text('expiresAt'), 0, 10);

    if ($title === '' || mb_strlen($title) > 255) {
        send_json(['message' => 'Title is required (255 characters max).'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM announcement_categories WHERE category_id = ?');
    $stmt->execute([$categoryId]);
    if (!$stmt->fetch()) {
        send_json(['message' => 'Select a valid category.'], 422);
    }
    if ($campusId) {
        $stmt = $pdo->prepare('SELECT 1 FROM campuses WHERE campus_id = ?');
        $stmt->execute([$campusId]);
        if (!$stmt->fetch()) {
            send_json(['message' => 'Select a valid campus.'], 422);
        }
    }
    if (
        !in_array($priority, ['low', 'normal', 'high', 'urgent'], true)
        || !in_array($status, ['draft', 'published', 'archived'], true)
    ) {
        send_json(['message' => 'Check the priority and status.'], 422);
    }
    if ($status === 'published' || $status === 'archived') {
        require_role($user, ['admin', 'editor']);
    }
    if (($published && !valid_date($published)) || ($expires && !valid_date($expires))
        || ($published && $expires && $expires < $published)
    ) {
        send_json(['message' => 'Check the publish and expiry dates.'], 422);
    }

    // new file = has data; same id = keep it; otherwise no attachment
    $file = is_array($in['attachment'] ?? null) ? $in['attachment'] : null;
    $documentId = null;
    if ($file && $existing && (int) ($file['id'] ?? 0) === (int) $existing['attachment_document_id']) {
        $documentId = $existing['attachment_document_id'];
    } elseif ($file) {
        $documentId = save_attachment($pdo, $file, $user['id']);
    }

    $values = [
        'title' => $title,
        'author_name' => $user['name'],
        'category_id' => $categoryId,
        'content' => clean_news_html((string) ($in['content'] ?? '')),
        'priority' => $priority,
        'status' => $status,
        'published_at' => $published ? "$published 00:00:00" : ($status === 'published' ? date('Y-m-d H:i:s') : null),
        'expires_at' => $expires ? "$expires 23:59:59" : null,
        'campus_id' => $campusId,
        'attachment_document_id' => $documentId,
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    if (!$id) {
        $values += ['created_by' => $user['id'], 'created_at' => date('Y-m-d H:i:s')];
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO announcements ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE announcements SET $set WHERE announcement_id = ?")->execute([...array_values($values), $id]);
        $newId = $id;
    }
    send_json(announcement_json(find_announcement($pdo, $newId)), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    find_announcement($pdo, $id);
    $pdo->prepare('DELETE FROM announcements WHERE announcement_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
