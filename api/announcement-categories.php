<?php
// Announcement categories: list, add, edit, delete

if (!preg_match('#^/api/announcement-categories(?:/(\d+))?$#', $path, $m)) {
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

$select = 'SELECT c.category_id AS id, c.name, c.slug, c.description,
    (SELECT COUNT(*) FROM announcements m WHERE m.category_id = c.category_id) AS contentCount
    FROM announcement_categories c';

if ($method === 'GET' && !$id) {
    $q = trim((string) ($_GET['q'] ?? ''));
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $stmt = $pdo->prepare("$select WHERE ? = '' OR c.name LIKE ? OR c.description LIKE ? ORDER BY c.name LIMIT 100");
    $stmt->execute([$q, $like, $like]);
    send_json($stmt->fetchAll());
}

if ($id) {
    $stmt = $pdo->prepare("$select WHERE c.category_id = ?");
    $stmt->execute([$id]);
    $current = $stmt->fetch();
    if (!$current) {
        send_json(['message' => 'Category not found.'], 404);
    }
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $name = trim((string) ($in['name'] ?? ''));
    $description = trim((string) ($in['description'] ?? '')) ?: null;
    if ($name === '' || mb_strlen($name) > 80 || mb_strlen((string) $description) > 5000) {
        send_json(['message' => 'Name is required (80 characters max). Description is 5000 max.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM announcement_categories WHERE name = ? AND category_id <> ?');
    $stmt->execute([$name, $id ?? 0]);
    if ($stmt->fetch()) {
        send_json(['message' => 'The name has already been taken.'], 422);
    }

    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: 'category';
    $stmt = $pdo->prepare('SELECT 1 FROM announcement_categories WHERE slug = ? AND category_id <> ?');
    $stmt->execute([$slug, $id ?? 0]);
    if ($stmt->fetch()) {
        $slug .= '-' . bin2hex(random_bytes(4));
    }

    if ($id) {
        $pdo->prepare('UPDATE announcement_categories SET name = ?, slug = ?, description = ? WHERE category_id = ?')
            ->execute([$name, $slug, $description, $id]);
        $newId = $id;
    } else {
        $pdo->prepare('INSERT INTO announcement_categories (name, slug, description) VALUES (?, ?, ?)')
            ->execute([$name, $slug, $description]);
        $newId = (int) $pdo->lastInsertId();
    }
    $stmt = $pdo->prepare("$select WHERE c.category_id = ?");
    $stmt->execute([$newId]);
    send_json($stmt->fetch(), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    if ($current['contentCount'] > 0) {
        send_json(['message' => 'Move the linked content to another category before deleting this category.'], 409);
    }
    $pdo->prepare('DELETE FROM announcement_categories WHERE category_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
