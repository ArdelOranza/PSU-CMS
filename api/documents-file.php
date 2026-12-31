<?php
// Opens or downloads a saved file: /api/documents/{id} (logged in) or /api/public/documents/{id}

if ($method !== 'GET' || !preg_match('#^/api/(public/|staff/)?documents/(\d+)$#', $path, $m)) {
    return;
}
$sql = 'SELECT * FROM documents d WHERE d.document_id = ?';
if (($m[1] ?? '') === 'public/') {
    $sql .= ' AND ' . public_document_sql()[1];
} else {
    require_user($pdo);
}
$stmt = $pdo->prepare($sql);
$stmt->execute([(int) $m[2]]);
$document = $stmt->fetch();

// Only allow files inside Laravel's storage folders
$file = null;
if ($document) {
    $storage = __DIR__ . '/../laravel-admin-api/storage/app';
    $saved = (string) $document['file_path'];
    if (strpos($saved, 'private/') === 0) {
        $file = realpath("$storage/$saved");
    } elseif (strpos($saved, '/storage/') === 0) {
        $file = realpath("$storage/public/" . substr($saved, strlen('/storage/')));
    }
    $root = realpath($storage);
    if (!$file || !$root || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
        $file = null;
    }
}
if (!$file) {
    send_json(['message' => 'File not found.'], 404);
}

$download = ($_GET['download'] ?? '1') !== '0';
if ($download) {
    $pdo->prepare('UPDATE documents SET download_count = download_count + 1 WHERE document_id = ?')
        ->execute([$document['document_id']]);
}
header('Content-Type: ' . ($document['mime_type'] ?: 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
$name = str_replace(['"', "\r", "\n"], '', $document['file_name'] ?: basename($file));
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename=\"$name\"");
readfile($file);
exit;
