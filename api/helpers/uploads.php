<?php
// Shared image and document upload helpers.

// Saves a base64 image (resized to 1200px max) and returns its media_id.
function save_image(PDO $pdo, string $dataUrl, int $userId): int
{
    if (!preg_match('#^data:image/(jpeg|png|gif|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
        send_json(['message' => 'The image format is invalid.'], 422);
    }
    $bytes = base64_decode($m[2], true);
    $info = $bytes === false ? false : @getimagesizefromstring($bytes);
    if (!$info || strlen($bytes) > 5 * 1024 * 1024 || $info[0] * $info[1] > 20000000
        || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        send_json(['message' => 'The image is invalid, too large, or over 5 MB.'], 422);
    }
    $source = @imagecreatefromstring($bytes);
    if (!$source) {
        send_json(['message' => 'The image cannot be read.'], 422);
    }
    $scale = min(1, 1200 / max($info[0], $info[1]));
    $w = max(1, (int) round($info[0] * $scale));
    $h = max(1, (int) round($info[1] * $scale));
    $canvas = imagecreatetruecolor($w, $h);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);

    $type = substr($info['mime'], 6); // jpeg, png, gif, webp
    $name = bin2hex(random_bytes(16)) . '.' . ($type === 'jpeg' ? 'jpg' : $type);
    $folder = __DIR__ . '/../../storage/app/public/media';
    if (!is_dir($folder)) {
        mkdir($folder, 0775, true);
    }
    $save = 'image' . $type;
    if (!$save($canvas, "$folder/$name")) {
        send_json(['message' => 'The image could not be saved.'], 500);
    }
    $size = filesize("$folder/$name");
    $pdo->prepare(
        'INSERT INTO media (file_name, file_path, file_type, file_size_kb, mime_type, file_size, uploaded_by)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$name, "/storage/media/$name", $info['mime'], (int) ceil($size / 1024), $info['mime'], $size, $userId]);
    return (int) $pdo->lastInsertId();
}

// Checks that an OOXML file is a ZIP archive containing the expected main part.
// Uses ZipArchive when available and falls back to reading the central directory
// directly so servers without the PHP zip extension can still accept Office files.
function attachment_ooxml_has_entry(string $bytes, string $requiredEntry): bool
{
    if (class_exists('ZipArchive')) {
        $tmp = tempnam(sys_get_temp_dir(), 'doc');
        if ($tmp === false) {
            return false;
        }
        try {
            if (file_put_contents($tmp, $bytes) !== strlen($bytes)) {
                return false;
            }
            $zip = new ZipArchive();
            if ($zip->open($tmp) !== true) {
                return false;
            }
            try {
                return $zip->locateName($requiredEntry) !== false;
            } finally {
                $zip->close();
            }
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    $length = strlen($bytes);
    if ($length < 22) {
        return false;
    }
    $eocd = -1;
    $min = max(0, $length - 22 - 65535);
    for ($i = $length - 22; $i >= $min; $i--) {
        if (substr($bytes, $i, 4) === "PK\x05\x06") {
            $eocd = $i;
            break;
        }
    }
    if ($eocd < 0) {
        return false;
    }
    $disk = unpack('v', substr($bytes, $eocd + 4, 2))[1] ?? 0;
    $cdDisk = unpack('v', substr($bytes, $eocd + 6, 2))[1] ?? 0;
    $entries = unpack('v', substr($bytes, $eocd + 10, 2))[1] ?? 0;
    $cdSize = unpack('V', substr($bytes, $eocd + 12, 4))[1] ?? 0;
    $cdOffset = unpack('V', substr($bytes, $eocd + 16, 4))[1] ?? 0;
    if ($disk !== 0 || $cdDisk !== 0 || $entries === 0 || $entries === 0xFFFF
        || $cdOffset === 0xFFFFFFFF || $cdOffset + $cdSize > $length) {
        return false;
    }
    $pos = $cdOffset;
    for ($n = 0; $n < $entries; $n++) {
        if ($pos + 46 > $length || substr($bytes, $pos, 4) !== "PK\x01\x02") {
            return false;
        }
        $nameLength = unpack('v', substr($bytes, $pos + 28, 2))[1] ?? 0;
        $extraLength = unpack('v', substr($bytes, $pos + 30, 2))[1] ?? 0;
        $commentLength = unpack('v', substr($bytes, $pos + 32, 2))[1] ?? 0;
        if ($pos + 46 + $nameLength > $length) {
            return false;
        }
        if (substr($bytes, $pos + 46, $nameLength) === $requiredEntry) {
            return true;
        }
        $pos += 46 + $nameLength + $extraLength + $commentLength;
    }
    return false;
}

// Saves a small attachment (300 KB max) and returns its document_id.
function save_attachment(PDO $pdo, array $file, int $userId): int
{
    $fail = fn(string $message) => send_json(['message' => $message], 422);

    if (!preg_match('#^data:[A-Za-z0-9.+/-]+;base64,([A-Za-z0-9+/=]+)$#', (string) ($file['data'] ?? ''), $m)) {
        $fail('Please reselect the attachment. Only files up to 300 KB are supported.');
    }
    $bytes = base64_decode($m[1], true);
    if ($bytes === false || strlen($bytes) > 300 * 1024) {
        $fail('Attachments over 300 KB are not supported.');
    }
    $name = mb_substr(basename((string) ($file['name'] ?? 'attachment')), 0, 200);
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $types = [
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
    if (!isset($types[$ext])) {
        $fail('The attachment file type is not allowed.');
    }

    // Check that the content really matches the extension
    $office = ['docx' => 'word/document.xml', 'xlsx' => 'xl/workbook.xml', 'pptx' => 'ppt/presentation.xml'];
    if (isset($office[$ext])) {
        $ok = attachment_ooxml_has_entry($bytes, $office[$ext]);
    } elseif (in_array($ext, ['doc', 'xls', 'ppt'], true)) {
        $ok = strncmp($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 8) === 0;
    } else {
        $ok = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) === $types[$ext];
    }
    if (!$ok) {
        $fail('The file contents do not match the file type.');
    }

    $folder = __DIR__ . '/../../storage/app/private/documents';
    if (!is_dir($folder)) {
        mkdir($folder, 0775, true);
    }
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (file_put_contents("$folder/$stored", $bytes) === false) {
        send_json(['message' => 'The file could not be saved.'], 500);
    }
    $pdo->prepare(
        'INSERT INTO documents (title, created_by, file_name, file_path, mime_type, file_size)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([pathinfo($name, PATHINFO_FILENAME), $userId, $name, "private/documents/$stored", $types[$ext], strlen($bytes)]);
    $documentId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO document_versions (document_id, uploaded_by, version_no, file_name, file_path, file_type, file_size_kb, created_at)
         VALUES (?, ?, 1, ?, ?, ?, ?, NOW())'
    )->execute([$documentId, $userId, $name, "private/documents/$stored", substr($types[$ext], 0, 20), (int) ceil(strlen($bytes) / 1024)]);
    return $documentId;
}
