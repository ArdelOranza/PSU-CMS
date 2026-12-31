<?php
declare(strict_types=1);

// Stored uploads: finding them on disk and sending them to the browser.
// Uploads live in plain-api/storage/uploads (and the old uploads/ folder).

const INLINE_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

/** Real path of a stored file, or null if missing or outside its upload folder. */
function storedFile(string $path): ?string
{
    $project = __DIR__ . '/../..';
    if (str_starts_with($path, '/storage/')) {
        $root = "$project/plain-api/storage/uploads/public";
        $file = "$root/" . substr($path, strlen('/storage/'));
    } elseif (str_starts_with($path, 'private/')) {
        $root = "$project/plain-api/storage/uploads/private";
        $file = "$root/" . substr($path, strlen('private/'));
    } else {
        $root = "$project/uploads";
        $file = "$project/" . ltrim($path, '/');
    }
    if (str_contains($path, "\0")) {
        return null;
    }
    $root = realpath($root);
    $file = realpath($file);

    return $root && $file && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file) ? $file : null;
}

/** ?download=... as a yes/no value. */
function wantsDownload(bool $default): bool
{
    return array_key_exists('download', $_GET) ? filter_var($_GET['download'], FILTER_VALIDATE_BOOLEAN) : $default;
}

function sendFile(string $path, ?string $mime, ?string $name, bool $download): never
{
    $file = storedFile($path) ?? fail(404, 'File not found.');
    header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($file));
    if ($download) {
        $name = $name ?: basename($file);
        $plain = preg_replace('/[^\x20-\x7E]|["\\\\%\/]/', '_', $name);
        header("Content-Disposition: attachment; filename=\"$plain\"; filename*=UTF-8''" . rawurlencode($name));
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
        readfile($file);
    }
    exit;
}

function sendDocument(int $id, bool $publicOnly): never
{
    $document = query(
        'SELECT d.file_path, d.mime_type, d.file_name FROM documents d WHERE d.document_id = ?'
        . ($publicOnly ? ' AND ' . documentRules()[2] : ''),
        [$id]
    )->fetch() ?: fail(404, 'Document not found.');

    $download = wantsDownload(true);
    if ($download) {
        query('UPDATE documents SET download_count = download_count + 1 WHERE document_id = ?', [$id]);
    }
    sendFile((string) $document['file_path'], $document['mime_type'], $document['file_name'], $download);
}

function findMediaFile(int $id): array
{
    return query('SELECT file_path, mime_type, file_name FROM media WHERE media_id = ?', [$id])->fetch()
        ?: fail(404, 'Media not found.');
}

/** Signed-in staff: any signed-in account. */
function staffDocument(array $user, int $id): never
{
    session_write_close();
    sendDocument($id, false);
}

function cmsDocument(array $user, int $id): never
{
    staffDocument($user, $id);
}

function cmsMedia(array $user, int $id): never
{
    session_write_close();
    $media = findMediaFile($id);
    $inline = in_array((string) $media['mime_type'], INLINE_IMAGE_TYPES, true);
    sendFile((string) $media['file_path'], $media['mime_type'], $media['file_name'], !$inline);
}

function publicDocument(int $id): never
{
    sendDocument($id, true);
}

/** Only images are public, and only while published content uses them. */
function publicMedia(int $id): never
{
    $media = findMediaFile($id);
    if (!in_array((string) $media['mime_type'], INLINE_IMAGE_TYPES, true) || !isPublicImage($id)) {
        fail(404, 'Media not found.');
    }
    sendFile((string) $media['file_path'], $media['mime_type'], $media['file_name'], wantsDownload(false));
}
