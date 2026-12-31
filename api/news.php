<?php
// News, public news, and /api/options. Uses shared helpers loaded by index.php

function find_news(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(NEWS_SQL . ' WHERE n.news_id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'News not found.'], 404);
    }
    return $row;
}

if ($method === 'GET' && $path === '/api/public/news') {
    $rows = $pdo->query(NEWS_SQL . " WHERE n.status = 'published' ORDER BY n.published_at DESC, n.news_id DESC LIMIT 100");
    send_json(array_map('news_json', $rows->fetchAll()));
}

// Dropdown choices used by the admin pages
if ($method === 'GET' && $path === '/api/options') {
    require_user($pdo);
    $all = fn(string $sql): array => $pdo->query($sql)->fetchAll();
    $column = fn(string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    send_json([
        'newsCategories' => $all('SELECT category_id AS id, name FROM news_categories ORDER BY name'),
        'announcementCategories' => $all('SELECT category_id AS id, name FROM announcement_categories ORDER BY name'),
        'eventCategories' => $all('SELECT category_id AS id, name, description FROM event_categories ORDER BY name'),
        'campuses' => $all('SELECT campus_id AS id, name, status FROM campuses ORDER BY name'),
        'colleges' => $all('SELECT college_id AS id, campus_id AS campusId, name, code, status FROM colleges ORDER BY name'),
        'departments' => $all('SELECT department_id AS id, college_id AS collegeId, campus_id AS campusId, name, status FROM departments ORDER BY name'),
        'documentCategories' => $all('SELECT category_id AS id, name, description FROM document_categories ORDER BY name'),
        'degreeLevels' => $column('SELECT DISTINCT degree_level FROM programs ORDER BY degree_level'),
        'userRoles' => $column('SELECT DISTINCT role FROM users ORDER BY role'),
    ]);
}

if (!preg_match('#^/api/news(?:/(\d+))?$#', $path, $m)) {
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
        $where[] = '(n.title LIKE ? OR n.author_name LIKE ? OR n.excerpt LIKE ? OR n.content LIKE ? OR c.name LIKE ?
            OR EXISTS (SELECT 1 FROM news_category_map m JOIN news_categories nc ON nc.category_id = m.category_id
                       WHERE m.news_id = n.news_id AND nc.name LIKE ?))';
        $params = array_fill(0, 6, '%' . addcslashes($q, '%_\\') . '%');
    }
    if (!empty($_GET['category'])) {
        $where[] = 'EXISTS (SELECT 1 FROM news_category_map m WHERE m.news_id = n.news_id AND m.category_id = ?)';
        $params[] = (int) $_GET['category'];
    }
    if (!empty($_GET['status'])) {
        $where[] = 'n.status = ?';
        $params[] = (string) $_GET['status'];
    }
    if (!empty($_GET['campus'])) {
        $where[] = '(n.campus_id IS NULL OR n.campus_id = ?)';
        $params[] = (int) $_GET['campus'];
    }
    $date = $_GET['date'] ?? '';
    if ($date === 'year') {
        $where[] = 'YEAR(n.published_at) = ?';
        $params[] = (int) date('Y');
    } elseif (in_array($date, ['7', '30', '90'], true)) {
        $where[] = 'DATE(n.published_at) BETWEEN ? AND ?';
        $params[] = date('Y-m-d', strtotime('-' . ((int) $date - 1) . ' days'));
        $params[] = date('Y-m-d');
    }
    $stmt = $pdo->prepare(NEWS_SQL . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY n.published_at DESC, n.news_id DESC LIMIT 100');
    $stmt->execute($params);
    send_json(array_map('news_json', $stmt->fetchAll()));
}

if ($method === 'GET') {
    send_json(news_json(find_news($pdo, $id)));
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $existing = $id ? find_news($pdo, $id) : null;
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 8 * 1024 * 1024) {
        send_json(['message' => 'The request is too large.'], 413);
    }
    $in = json_decode($raw, true) ?: [];
    $text = fn(string $key): string => trim((string) ($in[$key] ?? ''));

    $title = $text('title');
    $categoryId = (int) $text('categoryId');
    $campusId = (int) $text('campusId') ?: null;
    $author = $text('author') ?: $user['name'];
    $summary = $text('shortDescription');
    $status = $text('status');
    $published = $text('publishedAt');

    if ($title === '' || mb_strlen($title) > 255 || mb_strlen($author) > 150 || mb_strlen($summary) > 500) {
        send_json(['message' => 'Title is required. Limits: title 255, author 150, short description 500.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM news_categories WHERE category_id = ?');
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
    if (!in_array($status, ['draft', 'published', 'archived'], true) || ($published && !strtotime($published))) {
        send_json(['message' => 'Check the status and publish date.'], 422);
    }
    if ($status === 'published' || $status === 'archived') {
        require_role($user, ['admin', 'editor']);
    }

    $image = $in['image'] ?? null;
    $mediaId = $existing['cover_media_id'] ?? null;
    if ($image === '') {
        $mediaId = null;
    } elseif (is_string($image) && strpos($image, 'data:') === 0) {
        $mediaId = save_image($pdo, $image, $user['id']);
    }

    $values = [
        'title' => $title,
        'author_name' => $author,
        'excerpt' => $summary ?: null,
        'content' => clean_news_html((string) ($in['content'] ?? '')),
        'status' => $status,
        'published_at' => $published ? date('Y-m-d H:i:s', strtotime($published))
            : ($status === 'published' ? date('Y-m-d H:i:s') : null),
        'campus_id' => $campusId,
        'cover_media_id' => $mediaId,
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    $pdo->beginTransaction();
    if (!$id) {
        $slug = substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-'), 0, 230) ?: 'news';
        $check = $pdo->prepare('SELECT 1 FROM news WHERE slug = ?');
        $check->execute([$slug]);
        if ($check->fetch()) {
            $slug .= '-' . bin2hex(random_bytes(4));
        }
        $values += ['slug' => $slug, 'created_by' => $user['id'], 'created_at' => date('Y-m-d H:i:s')];
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO news ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE news SET $set WHERE news_id = ?")->execute([...array_values($values), $id]);
        $newId = $id;
    }
    $pdo->prepare('DELETE FROM news_category_map WHERE news_id = ?')->execute([$newId]);
    $pdo->prepare('INSERT INTO news_category_map (news_id, category_id) VALUES (?, ?)')->execute([$newId, $categoryId]);
    $pdo->commit();
    send_json(news_json(find_news($pdo, $newId)), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    find_news($pdo, $id);
    $pdo->prepare('DELETE FROM news WHERE news_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
