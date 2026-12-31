<?php
// Documents and document categories (admin + public list)

if (!preg_match('#^/api/(public/)?(documents|document-categories)(?:/(\d+))?$#', $path, $m)) {
    return;
}
$public = !empty($m[1]);
$isCategory = $m[2] === 'document-categories';
$id = isset($m[3]) ? (int) $m[3] : null;
if ($public && ($method !== 'GET' || $isCategory || $id)) {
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
    if ($isCategory) {
        block_author_write($user);
    } elseif ($method !== 'GET' && $id) {
        limit_author($user, 'documents', 'document_id', $id);
        // an author's upload is locked once the public can open it
        $stmt = $pdo->prepare('SELECT 1 FROM documents d WHERE d.document_id = ? AND ' . public_document_sql()[1]);
        $stmt->execute([$id]);
        if ($user['role'] === 'author' && $stmt->fetchColumn()) {
            forbid('This document is public. Ask an editor to make this change.');
        }
    }
}
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$text = fn(string $k): string => trim((string) ($in[$k] ?? ''));
$checkAccess = function (string $level) use (&$user): void {
    if (!in_array($level, ['public', 'private'], true)) {
        send_json(['message' => 'Select a valid access level.'], 422);
    }
    if ($user['role'] === 'author' && $level === 'public') {
        forbid('Authors cannot make documents public. Ask an editor.');
    }
};

// ---------- Categories ----------
if ($isCategory) {
    $select = 'SELECT c.category_id AS id, c.name, c.description,
        (SELECT COUNT(*) FROM documents d WHERE d.category_id = c.category_id) AS documentCount
        FROM document_categories c';

    if ($method === 'GET' && !$id) {
        send_json($pdo->query("$select ORDER BY c.name")->fetchAll());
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
        $name = $text('name');
        $description = $text('description') ?: null;
        if ($name === '' || mb_strlen($name) > 80 || mb_strlen((string) $description) > 255) {
            send_json(['message' => 'Name is required (80 max). Description is 255 max.'], 422);
        }
        $stmt = $pdo->prepare('SELECT 1 FROM document_categories WHERE name = ? AND category_id <> ?');
        $stmt->execute([$name, $id ?? 0]);
        if ($stmt->fetch()) {
            send_json(['message' => 'The name has already been taken.'], 422);
        }
        if ($id) {
            $pdo->prepare('UPDATE document_categories SET name = ?, description = ? WHERE category_id = ?')
                ->execute([$name, $description, $id]);
            $newId = $id;
        } else {
            $pdo->prepare('INSERT INTO document_categories (name, description) VALUES (?, ?)')
                ->execute([$name, $description]);
            $newId = (int) $pdo->lastInsertId();
        }
        $stmt = $pdo->prepare("$select WHERE c.category_id = ?");
        $stmt->execute([$newId]);
        send_json($stmt->fetch(), $id ? 200 : 201);
    }
    if ($method === 'DELETE' && $id) {
        if ($current['documentCount'] > 0) {
            send_json(['message' => 'Move or delete the documents in this category before deleting it.'], 409);
        }
        $pdo->prepare('DELETE FROM document_categories WHERE category_id = ?')->execute([$id]);
        send_json(['deleted' => true]);
    }
    send_json(['message' => 'Not found.'], 404);
}

// ---------- Documents ----------
$select = 'SELECT d.*, c.name AS category_name, u.full_name AS uploader
    FROM documents d
    LEFT JOIN document_categories c ON c.category_id = d.category_id
    LEFT JOIN users u ON u.user_id = d.created_by';

$format = function (array $row) use ($public): array {
    $row['access_level'] = $row['public_access'] ?? $row['access_level'];
    $base = 'http://' . $_SERVER['HTTP_HOST'] . '/api/';
    $prefix = !$public ? '' : ($row['access_level'] === 'public' ? 'public/' : 'staff/');
    $saved = (string) $row['file_path'];
    $storage = __DIR__ . '/../laravel-admin-api/storage/app/';
    $file = strpos($saved, 'private/') === 0 ? $storage . $saved
        : $storage . 'public/' . preg_replace('#^/storage/#', '', $saved);
    return [
        'id' => (int) $row['document_id'],
        'title' => $row['title'] ?? '',
        'fileName' => $row['file_name'],
        'mimeType' => $row['mime_type'],
        'fileSize' => $row['file_size'] === null ? null : (int) $row['file_size'],
        'categoryId' => $row['category_id'] === null ? null : (int) $row['category_id'],
        'categoryName' => $row['category_name'] ?? 'Uncategorized',
        'description' => $row['description'] ?? '',
        'accessLevel' => $row['access_level'],
        'downloadCount' => (int) $row['download_count'],
        'uploadedBy' => $row['uploader'] ?? '',
        'createdAt' => $row['created_at'],
        'available' => is_file($file),
        'url' => $base . $prefix . 'documents/' . $row['document_id'],
    ];
};

$find = function (int $findId) use ($pdo, $select): array {
    $stmt = $pdo->prepare("$select WHERE d.document_id = ?");
    $stmt->execute([$findId]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Document not found.'], 404);
    }
    return $row;
};

$checkCategory = function (?int $categoryId) use ($pdo): void {
    if ($categoryId) {
        $stmt = $pdo->prepare('SELECT 1 FROM document_categories WHERE category_id = ?');
        $stmt->execute([$categoryId]);
        if (!$stmt->fetch()) {
            send_json(['message' => 'Select a valid category.'], 422);
        }
    }
};

if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(d.title LIKE ? OR d.file_name LIKE ? OR d.description LIKE ?)';
        $params = array_fill(0, 3, '%' . addcslashes($q, '%_\\') . '%');
    }
    if (!empty($_GET['category'])) {
        $where[] = 'd.category_id = ?';
        $params[] = (int) $_GET['category'];
    }
    if ($public) {
        [$listed, $open] = public_document_sql();
        $where[] = $listed;
        $select = str_replace('SELECT d.*,', "SELECT d.*, CASE WHEN $open THEN 'public' ELSE 'private' END AS public_access,", $select);
    }
    $stmt = $pdo->prepare($select . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY d.document_id DESC LIMIT 100');
    $stmt->execute($params);
    send_json(array_map($format, $stmt->fetchAll()));
}

// UPLOAD
if ($method === 'POST' && !$id) {
    $categoryId = (int) $text('categoryId') ?: null;
    $title = $text('title');
    $description = $text('description');
    if ($text('fileName') === '' || mb_strlen($title) > 255 || mb_strlen($description) > 5000) {
        send_json(['message' => 'A file is required. Title is 255 max, description 5000 max.'], 422);
    }
    $checkCategory($categoryId);
    $access = $text('accessLevel') ?: 'private';
    $checkAccess($access);
    $newId = save_attachment($pdo, ['name' => $text('fileName'), 'data' => $in['data'] ?? ''], $user['id'],
        'documents', $access);
    $pdo->prepare("UPDATE documents SET title = COALESCE(NULLIF(?, ''), title), category_id = ?, description = ?
        WHERE document_id = ?")->execute([$title, $categoryId, $description ?: null, $newId]);
    send_json($format($find($newId)), 201);
}

// EDIT details (only the fields that were sent)
if ($method === 'PUT' && $id) {
    $current = $find($id);
    $title = array_key_exists('title', $in) ? ($text('title') ?: $current['title']) : $current['title'];
    $categoryId = array_key_exists('categoryId', $in) ? ((int) $text('categoryId') ?: null) : $current['category_id'];
    $description = array_key_exists('description', $in) ? ($text('description') ?: null) : $current['description'];
    if (mb_strlen($title) > 255 || mb_strlen((string) $description) > 5000) {
        send_json(['message' => 'Title is 255 max, description 5000 max.'], 422);
    }
    $checkCategory($categoryId ? (int) $categoryId : null);
    $access = array_key_exists('accessLevel', $in) ? $text('accessLevel') : $current['access_level'];
    if (array_key_exists('accessLevel', $in)) {
        $checkAccess($access);
    }
    $pdo->prepare('UPDATE documents SET title = ?, category_id = ?, description = ?, access_level = ? WHERE document_id = ?')
        ->execute([$title, $categoryId, $description, $access, $id]);
    send_json($format($find($id)));
}

if ($method === 'DELETE' && $id) {
    $current = $find($id);
    $stmt = $pdo->prepare('SELECT 1 FROM announcements WHERE attachment_document_id = ?');
    $stmt->execute([$id]);
    if ($stmt->fetch()) {
        send_json(['message' => 'This document is attached to an announcement. Remove it there first.'], 409);
    }
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM document_versions WHERE document_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM documents WHERE document_id = ?')->execute([$id]);
    $pdo->commit();
    // only remove files that this app uploaded
    if (preg_match('#^private/(documents|attachments)/[A-Za-z0-9._-]+$#', (string) $current['file_path'])) {
        $file = __DIR__ . '/../laravel-admin-api/storage/app/' . $current['file_path'];
        if (is_file($file)) {
            unlink($file);
        }
    }
    send_json(['deleted' => true]);
}
