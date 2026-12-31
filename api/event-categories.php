<?php
// Event categories: list, add, edit, delete. Included by index.php after auth.php

if (!preg_match('#^/api/event-categories(?:/(\d+))?$#', $path, $m)) {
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

if ($method === 'GET' && !$id) {
    $q = trim((string) ($_GET['q'] ?? ''));
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $stmt = $pdo->prepare(
        "SELECT category_id AS id, name, description FROM event_categories
         WHERE ? = '' OR name LIKE ? OR description LIKE ?
         ORDER BY name"
    );
    $stmt->execute([$q, $like, $like]);
    send_json($stmt->fetchAll());
}

if ($id) {
    $stmt = $pdo->prepare('SELECT 1 FROM event_categories WHERE category_id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) {
        send_json(['message' => 'Category not found.'], 404);
    }
}

// Add (POST) or edit (PUT)
if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $name = trim((string) ($input['name'] ?? ''));
    $description = trim((string) ($input['description'] ?? '')) ?: null;

    if ($name === '' || mb_strlen($name) > 100 || mb_strlen((string) $description) > 5000) {
        send_json(['message' => 'Name is required (100 characters max). Description is 5000 max.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM event_categories WHERE name = ? AND category_id <> ?');
    $stmt->execute([$name, $id ?? 0]);
    if ($stmt->fetch()) {
        send_json(['message' => 'The name has already been taken.'], 422);
    }

    if ($method === 'POST') {
        $pdo->prepare('INSERT INTO event_categories (name, description) VALUES (?, ?)')
            ->execute([$name, $description]);
        $id = (int) $pdo->lastInsertId();
        // Laravel also copies the new number into the "id" column
        $pdo->prepare('UPDATE event_categories SET id = ? WHERE category_id = ?')->execute([$id, $id]);
    } else {
        $pdo->prepare('UPDATE event_categories SET name = ?, description = ? WHERE category_id = ?')
            ->execute([$name, $description, $id]);
    }
    send_json(['id' => $id, 'name' => $name, 'description' => $description], $method === 'POST' ? 201 : 200);
}

if ($method === 'DELETE' && $id) {
    $stmt = $pdo->prepare('SELECT 1 FROM events WHERE category_id = ? LIMIT 1');
    $stmt->execute([$id]);
    if ($stmt->fetch()) {
        send_json(['message' => 'Move or delete events that use this category first.'], 409);
    }
    $pdo->prepare('DELETE FROM event_categories WHERE category_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
