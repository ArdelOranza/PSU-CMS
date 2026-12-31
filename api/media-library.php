<?php
// Media Library (logged in). Uses save_image() from events.php

if (!preg_match('#^/api/media(?:/(\d+)(/metadata)?)?$#', $path, $m)) {
    return;
}
$id = isset($m[1]) ? (int) $m[1] : null;
$isMetadata = !empty($m[2]);
$user = require_user($pdo);
if (!in_array($user['role'], ['admin', 'editor', 'author'], true)) {
    send_json(['message' => 'You do not have permission for this action.'], 403);
}
if ($method !== 'GET') {
    check_csrf_header();
}
if ($method !== 'GET' && $id) {
    limit_author($user, 'media', 'media_id', $id, null, 'uploaded_by');
}

// Show the image file itself
if ($method === 'GET' && $id && !$isMetadata) {
    $mediaId = $id;
    require __DIR__ . '/public-media.php';
}

$format = function (array $row): array {
    $saved = (string) $row['file_path'];
    $file = __DIR__ . '/../laravel-admin-api/storage/app/public/' . preg_replace('#^/storage/#', '', $saved);
    return [
        'id' => (int) $row['media_id'],
        'fileName' => $row['file_name'],
        'title' => $row['title'] ?? '',
        'mimeType' => $row['mime_type'],
        'fileSize' => $row['file_size'] === null ? null : (int) $row['file_size'],
        'altText' => $row['alt_text'] ?? '',
        'caption' => $row['caption'] ?? '',
        'description' => $row['description'] ?? '',
        'createdAt' => $row['created_at'],
        'available' => is_file($file),
        'url' => 'http://' . $_SERVER['HTTP_HOST'] . '/api/media/' . $row['media_id'],
    ];
};
$find = function (int $findId) use ($pdo, $format): array {
    $stmt = $pdo->prepare('SELECT * FROM media WHERE media_id = ?');
    $stmt->execute([$findId]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Media not found.'], 404);
    }
    return $format($row);
};

if ($method === 'GET' && !$id) {
    $like = '%' . addcslashes(trim((string) ($_GET['q'] ?? '')), '%_\\') . '%';
    $sql = 'SELECT * FROM media';
    $params = [];
    if ($like !== '%%') {
        $sql .= ' WHERE file_name LIKE ? OR title LIKE ? OR alt_text LIKE ? OR caption LIKE ?';
        $params = [$like, $like, $like, $like];
    }
    $stmt = $pdo->prepare($sql . ' ORDER BY media_id DESC LIMIT 100');
    $stmt->execute($params);
    send_json(array_map($format, $stmt->fetchAll()));
}
if ($method === 'GET') {
    send_json($find($id));
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$limits = ['title' => ['title', 200], 'altText' => ['alt_text', 255], 'caption' => ['caption', 255], 'description' => ['description', 5000]];
$values = [];
foreach ($limits as $key => [$column, $max]) {
    if (array_key_exists($key, $in)) {
        $value = trim((string) $in[$key]);
        if (mb_strlen($value) > $max) {
            send_json(['message' => "$key is too long."], 422);
        }
        $values[$column] = $value ?: null;
    }
}
$saveDetails = function (int $mediaId) use ($pdo, $values): void {
    if ($values) {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE media SET $set WHERE media_id = ?")->execute([...array_values($values), $mediaId]);
    }
};

if ($method === 'POST' && !$id) {
    $newId = save_image($pdo, (string) ($in['data'] ?? ''), $user['id']);
    $saveDetails($newId);
    send_json($find($newId), 201);
}
if ($method === 'PUT' && $id && !$isMetadata) {
    $find($id);
    $saveDetails($id);
    send_json($find($id));
}
if ($method === 'DELETE' && $id && !$isMetadata) {
    $find($id);
    $uses = ['news' => 'cover_media_id', 'events' => 'cover_media_id', 'colleges' => 'logo_media_id',
        'faculty_staff' => 'photo_media_id', 'homepage_section_items' => 'media_id', 'themes' => 'preview_media_id',
        'users' => 'avatar_media_id'];
    $uses = array_map(fn($t, $c) => [$t, "$c = ?"], array_keys($uses), $uses);
    $uses[] = ['colleges', 'header_media_id = ?'];
    $uses[] = ['site_settings', "setting_key = 'logo_media_id' AND setting_value = ?"];
    foreach ($uses as [$table, $condition]) {
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM $table WHERE $condition LIMIT 1");
            $stmt->execute([$id]);
        } catch (PDOException $e) {
            // skip only a table or column that does not exist
            if (!in_array($e->getCode(), ['42S02', '42S22'], true)) {
                throw $e;
            }
            continue;
        }
        if ($stmt->fetch()) {
            send_json(['message' => 'This media file is in use. Remove its references before deleting it.'], 409);
        }
    }
    $stmt = $pdo->prepare('SELECT file_path FROM media WHERE media_id = ?');
    $stmt->execute([$id]);
    $saved = (string) $stmt->fetchColumn();
    $pdo->prepare('DELETE FROM media WHERE media_id = ?')->execute([$id]);
    $file = __DIR__ . '/../laravel-admin-api/storage/app/public' . substr($saved, strlen('/storage'));
    if (preg_match('#^/storage/media/[A-Za-z0-9-]+\.[a-z]+$#', $saved) && is_file($file)) {
        unlink($file);
    }
    send_json(['deleted' => true]);
}
send_json(['message' => 'Not found.'], 404);
