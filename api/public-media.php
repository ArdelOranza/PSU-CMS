<?php
$stmt = $pdo->prepare('SELECT file_path, mime_type FROM media WHERE media_id = ?');
$stmt->execute([$mediaId]);
$media = $stmt->fetch();

// Only serve images saved in Laravel's public media folder
$allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
if (!$media || !in_array($media['mime_type'], $allowed, true)
    || !preg_match('#^/storage/media/[A-Za-z0-9-]+\.(jpg|png|gif|webp)$#', $media['file_path'])) {
    send_json(['message' => 'Image not found.'], 404);
}

$file = __DIR__ . '/../laravel-admin-api/storage/app/public' . substr($media['file_path'], strlen('/storage'));
if (!is_file($file)) {
    send_json(['message' => 'Image not found.'], 404);
}
header('Content-Type: ' . $media['mime_type']);
readfile($file);
exit;
