<?php
// Opens or downloads a saved file: /api/documents/{id} (logged in) or /api/public/documents/{id}

if ($method !== 'GET' || !preg_match('#^/api/(public/|staff/)?documents/(\d+)$#', $path, $m)) {
    return;
}
$sql = 'SELECT * FROM documents WHERE document_id = ?';
if (($m[1] ?? '') === 'public/') {
    $sql .= " AND access_level = 'public'";
} else {
    require_user($pdo);
}
$stmt = $pdo->prepare($sql);
$stmt->execute([(int) $m[2]]);
$document = $stmt->fetch();

// Only allow files inside the application's storage folders
$file = null;
if ($document) {
    $storage = __DIR__ . '/../storage/app';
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
$mime = strtolower(trim((string) ($document['mime_type'] ?: 'application/octet-stream')));
$inlineAllowed = ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'];
if (!$download && !in_array($mime, $inlineAllowed, true)) {
    $download = true;
}
if ($download) {
    $pdo->prepare('UPDATE documents SET download_count = download_count + 1 WHERE document_id = ?')
        ->execute([$document['document_id']]);
}
if (($m[1] ?? '') !== 'public/') {
    header('Cache-Control: no-store, private');
}
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
$name = str_replace(['"', "\r", "\n", '\\', '/'], '', $document['file_name'] ?: basename($file));
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename=\"$name\"");
readfile($file);
exit;
