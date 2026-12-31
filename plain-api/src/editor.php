<?php
declare(strict_types=1);

// Helpers for CMS editors: cleaning rich text and saving uploaded images.

/**
 * Allow-list cleaner for editor HTML. Links keep only an http(s)/mailto address;
 * images (news and announcements only) keep only an inline data: image.
 */
function sanitizeRichText(string $html, bool $allowImages = false): string
{
    $tags = '<p><br><strong><b><em><i><u><ul><ol><li><a><blockquote><h1><h2><h3>';
    $clean = preg_replace('#<(script|style|iframe|object|embed|template)\b.*?</\1\s*>#is', '', $html) ?? $html;
    // News and announcements may also hold pictures and tables.
    $extra = $allowImages ? '<img><table><thead><tbody><tfoot><tr><th><td><caption>' : '';
    $clean = strip_tags($clean, $tags . $extra);
    $escape = fn (string $text) => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $attribute = function (string $name, string $attributes): ?string {
        if (!preg_match('/\b' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $attributes, $m)) {
            return null;
        }
        return html_entity_decode(trim($m[1] !== '' ? $m[1] : ($m[2] ?? '')));
    };

    $clean = preg_replace_callback('/<a\b([^>]*)>/i', function (array $m) use ($attribute, $escape) {
        $url = $attribute('href', $m[1]);
        if ($url !== null && preg_match('#^(https?://[^\s<>"\']+|mailto:[^\s<>"\']+)$#i', $url)) {
            return '<a href="' . $escape($url) . '" target="_blank" rel="noopener noreferrer">';
        }
        return '<a>';
    }, $clean) ?? $clean;

    if ($allowImages) {
        $withImages = preg_replace_callback('/<img\b([^>]*+)>/i', function (array $m) use ($attribute, $escape) {
            $url = $attribute('src', $m[1]);
            if ($url === null || !preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=]+$#i', $url)) {
                return '';
            }
            $alt = (string) $attribute('alt', $m[1]);
            return '<img src="' . $escape($url) . '"' . ($alt !== '' ? ' alt="' . $escape($alt) . '"' : '') . '>';
        }, $clean);
        // If the pattern gave up on very large input, drop every image.
        $clean = $withImages ?? strip_tags($clean, str_replace('<img>', '', $tags . $extra));
    }

    $clean = preg_replace('/<(p|br|strong|b|em|i|u|ul|ol|li|blockquote|h1|h2|h3)\b[^>]*>/i', '<$1>', $clean) ?? $clean;

    // Table tags lose every attribute except a cell's colspan and rowspan.
    $clean = preg_replace('/<(table|thead|tbody|tfoot|tr|caption)\b[^>]*>/i', '<$1>', $clean) ?? $clean;
    $clean = preg_replace_callback('/<(td|th)\b([^>]*)>/i', function (array $m) {
        preg_match_all('/(?<![-\w])(colspan|rowspan)\s*=\s*["\']?(\d{1,2})\b/i', $m[2], $spans, PREG_SET_ORDER);
        $kept = '';
        foreach ($spans as $span) {
            $kept .= ' ' . strtolower($span[1]) . '="' . $span[2] . '"';
        }
        return '<' . strtolower($m[1]) . $kept . '>';
    }, $clean) ?? strip_tags($clean);

    return trim($clean);
}

/**
 * Validate, re-encode and save a data: URL image, and add it to the media library.
 * Returns [media id, path on disk] so a failed save can remove the file.
 */
function storeImage(string $dataUrl, int $userId): array
{
    if (!preg_match('#^data:image/(jpeg|png|gif|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $matches)) {
        fail(422, 'The image format is invalid.');
    }
    $bytes = base64_decode($matches[2], true);
    if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024) {
        fail(422, 'The image is invalid or exceeds 5 MB.');
    }
    if (!function_exists('imagecreatefromstring') || !class_exists('finfo')) {
        fail(503, 'Image processing support is unavailable on this server.');
    }
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if (!isset($extensions[$mime])) {
        fail(422, 'The image type is not allowed.');
    }
    $info = @getimagesizefromstring($bytes);
    if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 20000000) {
        fail(422, 'The image dimensions are invalid or too large.');
    }
    $source = @imagecreatefromstring($bytes) ?: fail(422, 'The image cannot be decoded.');

    $width = imagesx($source);
    $height = imagesy($source);
    $scale = min(1, 1200 / max($width, $height));
    $newWidth = max(1, (int) round($width * $scale));
    $newHeight = max(1, (int) round($height * $scale));
    $canvas = imagecreatetruecolor($newWidth, $newHeight);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

    $folder = __DIR__ . '/../../plain-api/storage/uploads/public/media';
    if (!is_dir($folder)) {
        mkdir($folder, 0775, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    $file = "$folder/$name";
    $saved = match ($mime) {
        'image/jpeg' => imagejpeg($canvas, $file, 82),
        'image/png' => imagepng($canvas, $file),
        'image/gif' => imagegif($canvas, $file),
        default => imagewebp($canvas, $file, 82),
    };
    if (!$saved) {
        fail(500, 'The uploaded image could not be stored.');
    }

    $size = filesize($file);
    try {
        query(
            'INSERT INTO media (file_name, file_path, file_type, file_size_kb, mime_type, file_size, uploaded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$name, "/storage/media/$name", $mime, (int) ceil($size / 1024), $mime, $size, $userId]
        );
    } catch (Throwable $e) {
        unlink($file);
        throw $e;
    }

    return [(int) db()->lastInsertId(), $file];
}

// Sent as base64, so the request is about a third bigger and must stay under the 8 MB request limit.
const ATTACHMENT_MAX_BYTES = 5 * 1024 * 1024;
const ATTACHMENT_MAX_CHARS = 7000000;

/**
 * Check and save an attachment sent as a data: URL, with its first version.
 * Returns [document id, path on disk] so a failed save can remove the file.
 */
function storeDocument(array $attachment, int $userId, array $details = [], string $kind = 'documents'): array
{
    $data = (string) ($attachment['data'] ?? '');
    if (!preg_match('#^data:([A-Za-z0-9.+/-]+);base64,([A-Za-z0-9+/=]+)$#', $data, $matches)) {
        fail(422, 'Please reselect the attachment before saving.');
    }
    $bytes = base64_decode($matches[2], true);
    if ($bytes === false || strlen($bytes) > ATTACHMENT_MAX_BYTES) {
        fail(422, 'Attachments over 5 MB are not supported.');
    }
    $name = basename((string) ($attachment['name'] ?? 'attachment'));
    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!isset(DOCUMENT_TYPES[$extension])) {
        fail(422, 'The attachment file type is not allowed.');
    }
    $mime = documentMime($bytes, $extension)
        ?? fail(422, 'The file contents do not match a supported document type.');

    $folder = __DIR__ . "/../../plain-api/storage/uploads/private/$kind";
    if (!is_dir($folder)) {
        mkdir($folder, 0775, true);
    }
    $title = pathinfo($name, PATHINFO_FILENAME);
    $stored = bin2hex(random_bytes(16)) . '-' . substr(slugify($title), 0, 100) . ".$extension";
    $file = "$folder/$stored";
    if (file_put_contents($file, $bytes) !== strlen($bytes)) {
        fail(500, 'The uploaded document could not be stored.');
    }

    $path = "private/$kind/$stored";
    try {
        query(
            'INSERT INTO documents
                 (title, category_id, description, created_by, file_name, file_path, mime_type, file_size,
                  access_level)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$details['title'] ?? $title, $details['categoryId'] ?? null, $details['description'] ?? null,
             $userId, $name, $path, $mime, strlen($bytes),
             $details['accessLevel'] ?? 'private']
        );
        $id = (int) db()->lastInsertId();
        // file_type holds 20 characters; Office type names are longer.
        query(
            'INSERT INTO document_versions
                 (document_id, uploaded_by, version_no, file_name, file_path, file_type, file_size_kb, created_at)
             VALUES (?, ?, 1, ?, ?, ?, ?, ?)',
            [$id, $userId, $name, $path, substr($mime, 0, 20), (int) ceil(strlen($bytes) / 1024), now()]
        );
    } catch (Throwable $e) {
        unlink($file);
        throw $e;
    }

    return [$id, $file];
}

const DOCUMENT_TYPES = [
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'ppt' => 'application/vnd.ms-powerpoint',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'txt' => 'text/plain',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
];

/** The file's real type if its contents match the extension, otherwise null. */
function documentMime(string $bytes, string $extension): ?string
{
    if (!class_exists('finfo')) {
        fail(503, 'File checking support is unavailable on this server.');
    }
    $expected = DOCUMENT_TYPES[$extension];
    $detected = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream';

    if (in_array($extension, ['docx', 'xlsx', 'pptx'], true)) {
        $zipTypes = [$expected, 'application/zip', 'application/x-zip', 'application/x-zip-compressed'];
        return in_array($detected, $zipTypes, true) && isOfficeZip($bytes, $extension) ? $expected : null;
    }
    if (in_array($extension, ['doc', 'xls', 'ppt'], true)) {
        return str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")
            && in_array($detected, [$expected, 'application/x-ole-storage'], true) ? $expected : null;
    }
    if ($detected !== $expected
        || ($extension === 'pdf' && !str_starts_with($bytes, '%PDF-'))
        || (in_array($extension, ['png', 'jpg', 'jpeg'], true) && @getimagesizefromstring($bytes) === false)) {
        return null;
    }
    return $expected;
}

/** Does the zip contain what a Word, Excel or PowerPoint file must contain? */
function isOfficeZip(string $bytes, string $extension): bool
{
    [$entry, $type] = [
        'docx' => ['word/document.xml', 'wordprocessingml.document.main+xml'],
        'xlsx' => ['xl/workbook.xml', 'spreadsheetml.sheet.main+xml'],
        'pptx' => ['ppt/presentation.xml', 'presentationml.presentation.main+xml'],
    ][$extension];
    if (!class_exists('ZipArchive')) {
        fail(503, 'ZIP support is required to validate Office Open XML documents.');
    }
    $temporary = tempnam(sys_get_temp_dir(), 'cms-openxml-');
    file_put_contents($temporary, $bytes);
    try {
        $zip = new ZipArchive();
        if ($zip->open($temporary, ZipArchive::RDONLY) !== true) {
            return false;
        }
        $stat = $zip->statName('[Content_Types].xml');
        $valid = is_array($stat) && $stat['size'] <= 65536 && $zip->locateName($entry) !== false
            && str_contains((string) $zip->getFromName('[Content_Types].xml'),
                "application/vnd.openxmlformats-officedocument.$type");
        $zip->close();
        return $valid;
    } finally {
        unlink($temporary);
    }
}
