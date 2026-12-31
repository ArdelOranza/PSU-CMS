<?php
// Announcements (admin + public). Uses valid_date() from events.php and clean_news_html() from news.php

const ANN_SQL = "SELECT a.*, c.name AS campus_name, u.full_name AS creator_name, ac.name AS category_name,
    d.document_id, d.file_name, d.file_path, d.mime_type, d.file_size, d.access_level
    FROM announcements a
    LEFT JOIN campuses c ON c.campus_id = a.campus_id
    LEFT JOIN users u ON u.user_id = a.created_by
    LEFT JOIN documents d ON d.document_id = a.attachment_document_id
    LEFT JOIN announcement_categories ac ON ac.category_id = a.category_id";

function announcement_json(array $row, bool $public = false): array
{
    $base = api_base_url();
    $attachment = null;
    $banner = '';
    if ($row['document_id']) {
        $attachment = [
            'id' => (int) $row['document_id'],
            'name' => $row['file_name'],
            'size' => (int) $row['file_size'],
            'type' => $row['mime_type'] ?? '',
            'url' => $base . ($public ? 'public/' : '') . 'documents/' . $row['document_id'],
        ];
        if ($row['access_level'] === 'public' && strpos((string) $row['mime_type'], 'image/') === 0) {
            $banner = $base . 'public/documents/' . $row['document_id'] . '?download=0';
        }
    }
    return [
        'id' => (int) $row['announcement_id'],
        'title' => $row['title'],
        'categoryId' => (string) $row['category_id'],
        'category' => $row['category_name'] ?? '',
        'author' => $row['creator_name'] ?? '',
        'campusId' => (string) $row['campus_id'],
        'campus' => $row['campus_name'] ?: 'All Campuses',
        'priority' => $row['priority'],
        'publishedAt' => $row['published_at'] ? substr($row['published_at'], 0, 10) : '',
        'expiresAt' => $row['expires_at'] ? substr($row['expires_at'], 0, 10) : '',
        'status' => $row['status'],
        'content' => $row['content'] ?? '',
        'attachment' => $attachment,
        'banner' => $banner,
    ];
}

function find_announcement(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(ANN_SQL . ' WHERE a.announcement_id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Announcement not found.'], 404);
    }
    return $row;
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

// Saves a small attachment (300 KB max) and returns its document_id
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

    $folder = __DIR__ . '/../storage/app/private/documents';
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

if ($method === 'GET' && $path === '/api/public/announcements') {
    $stmt = $pdo->prepare(ANN_SQL . " WHERE a.status = 'published'
        AND (a.published_at IS NULL OR DATE(a.published_at) <= ?)
        AND (a.expires_at IS NULL OR DATE(a.expires_at) >= ?)
        ORDER BY a.published_at DESC, a.announcement_id DESC LIMIT 100");
    $stmt->execute([date('Y-m-d'), date('Y-m-d')]);
    send_json(array_map(fn($row) => announcement_json($row, true), $stmt->fetchAll()));
}

if (!preg_match('#^/api/announcements(?:/(\d+))?$#', $path, $m)) {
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

if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(a.title LIKE ? OR a.content LIKE ? OR u.full_name LIKE ? OR c.name LIKE ? OR ac.name LIKE ?)';
        $params = array_fill(0, 5, '%' . addcslashes($q, '%_\\') . '%');
    }
    foreach (['category' => 'a.category_id', 'priority' => 'a.priority'] as $key => $column) {
        if (!empty($_GET[$key])) {
            $where[] = "$column = ?";
            $params[] = (string) $_GET[$key];
        }
    }
    $status = (string) ($_GET['status'] ?? '');
    if ($status === 'expired') {
        $where[] = "a.status = 'published' AND a.expires_at < ?";
        $params[] = date('Y-m-d H:i:s');
    } elseif ($status !== '') {
        $where[] = 'a.status = ?';
        $params[] = $status;
    }
    if (!empty($_GET['campus'])) {
        $where[] = '(a.campus_id IS NULL OR a.campus_id = ?)';
        $params[] = (int) $_GET['campus'];
    }
    $date = $_GET['date'] ?? '';
    if ($date === 'year') {
        $where[] = 'YEAR(a.published_at) = ?';
        $params[] = (int) date('Y');
    } elseif (in_array($date, ['7', '30', '90'], true)) {
        $where[] = 'DATE(a.published_at) BETWEEN ? AND ?';
        $params[] = date('Y-m-d', strtotime('-' . ((int) $date - 1) . ' days'));
        $params[] = date('Y-m-d');
    }
    $stmt = $pdo->prepare(ANN_SQL . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY a.published_at DESC, a.announcement_id DESC LIMIT 100');
    $stmt->execute($params);
    send_json(array_map(fn($row) => announcement_json($row), $stmt->fetchAll()));
}

if ($method === 'GET') {
    send_json(announcement_json(find_announcement($pdo, $id)));
}

if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $existing = $id ? find_announcement($pdo, $id) : null;
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 8 * 1024 * 1024) {
        send_json(['message' => 'The request is too large.'], 413);
    }
    $in = json_decode($raw, true) ?: [];
    $text = fn(string $key): string => trim((string) ($in[$key] ?? ''));

    $title = $text('title');
    $categoryId = (int) $text('categoryId');
    $campusId = (int) $text('campusId') ?: null;
    $priority = $text('priority');
    $status = $text('status');
    $published = substr($text('publishedAt'), 0, 10);
    $expires = substr($text('expiresAt'), 0, 10);

    if ($title === '' || mb_strlen($title) > 255) {
        send_json(['message' => 'Title is required (255 characters max).'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM announcement_categories WHERE category_id = ?');
    $stmt->execute([$categoryId]);
    if (!$stmt->fetch()) {
        send_json(['message' => 'Select a valid category.'], 422);
    }
    if ($campusId) {
        $stmt = $pdo->prepare('SELECT 1 FROM campuses WHERE campus_id = ?');
        $stmt->execute([$campusId]);
        if (!$stmt->fetch()) {
            send_json(['message' => 'Select a valid campus.'], 422);
        }
    }
    if (
        !in_array($priority, ['low', 'normal', 'high', 'urgent'], true)
        || !in_array($status, ['draft', 'published', 'archived'], true)
    ) {
        send_json(['message' => 'Check the priority and status.'], 422);
    }
    if (($published && !valid_date($published)) || ($expires && !valid_date($expires))
        || ($published && $expires && $expires < $published)
    ) {
        send_json(['message' => 'Check the publish and expiry dates.'], 422);
    }

    // new file = has data; same id = keep it; otherwise no attachment
    $file = is_array($in['attachment'] ?? null) ? $in['attachment'] : null;
    $documentId = null;
    if ($file && $existing && (int) ($file['id'] ?? 0) === (int) $existing['attachment_document_id']) {
        $documentId = $existing['attachment_document_id'];
    } elseif ($file) {
        $documentId = save_attachment($pdo, $file, $user['id']);
    }

    $values = [
        'title' => $title,
        'author_name' => $user['name'],
        'category_id' => $categoryId,
        'content' => clean_news_html((string) ($in['content'] ?? '')),
        'priority' => $priority,
        'status' => $status,
        'published_at' => $published ? "$published 00:00:00" : ($status === 'published' ? date('Y-m-d H:i:s') : null),
        'expires_at' => $expires ? "$expires 23:59:59" : null,
        'campus_id' => $campusId,
        'attachment_document_id' => $documentId,
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    if (!$id) {
        $values += ['created_by' => $user['id'], 'created_at' => date('Y-m-d H:i:s')];
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO announcements ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE announcements SET $set WHERE announcement_id = ?")->execute([...array_values($values), $id]);
        $newId = $id;
    }
    send_json(announcement_json(find_announcement($pdo, $newId)), $id ? 200 : 201);
}

if ($method === 'DELETE' && $id) {
    find_announcement($pdo, $id);
    $pdo->prepare('DELETE FROM announcements WHERE announcement_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
