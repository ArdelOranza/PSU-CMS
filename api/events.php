<?php
// Events: list, view, add, edit, delete. Included by index.php after auth.php

if (!preg_match('#^/api/events(?:/(\d+))?$#', $path, $m)) {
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

const EVENT_SQL = "SELECT e.*, ec.name AS category_name, cp.name AS campus_name
    FROM events e
    JOIN event_categories ec ON ec.category_id = e.category_id
    LEFT JOIN campuses cp ON cp.campus_id = e.campus_id";

function event_json(array $row): array
{
    $start = strtotime($row['start_at']);
    $end = $row['end_at'] ? strtotime($row['end_at']) : null;
    $known = ['published', 'completed', 'cancelled', 'archived'];

    return [
        'id' => (int) $row['event_id'],
        'title' => $row['title'],
        'categoryId' => (string) $row['category_id'],
        'categoryName' => $row['category_name'],
        'description' => $row['description'] ?? '',
        'campus' => $row['campus_name'] ?? '',
        'venue' => $row['venue'] ?? '',
        'startDate' => date('Y-m-d', $start),
        'endDate' => date('Y-m-d', $end ?? $start),
        'startTime' => date('H:i', $start),
        'endTime' => $end ? date('H:i', $end) : '',
        'organizer' => $row['organizer'] ?? '',
        'state' => in_array($row['status'], $known, true) ? $row['status'] : 'draft',
        'banner' => $row['cover_media_id']
            ? 'http://' . $_SERVER['HTTP_HOST'] . '/api/public/media/' . $row['cover_media_id']
            : '',
    ];
}

// upcoming / ongoing / completed is computed from the dates
function event_status(array $event): string
{
    if ($event['state'] !== 'published') {
        return $event['state'];
    }
    $now = time();
    if ($now < strtotime($event['startDate'] . ' ' . $event['startTime'])) {
        return 'upcoming';
    }
    $end = strtotime($event['endDate'] . ' ' . ($event['endTime'] ?: '23:59'));
    return $now > $end ? 'completed' : 'ongoing';
}

function find_event(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare(EVENT_SQL . ' WHERE e.event_id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Event not found.'], 404);
    }
    return $row;
}

// Same allow-list as sanitizeRichText() in Laravel
function clean_html(string $html): string
{
    $html = preg_replace('#<(script|style|iframe|object|embed|template)\b.*?</\1\s*>#is', '', $html) ?? '';
    $html = strip_tags($html, '<p><br><strong><b><em><i><u><ul><ol><li><a><blockquote><h1><h2><h3>');
    $html = preg_replace_callback('/<a\b([^>]*)>/i', function (array $m): string {
        if (preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[1], $h)) {
            $url = html_entity_decode(trim($h[1] !== '' ? $h[1] : ($h[2] ?? '')));
            if (preg_match('#^(https?://[^\s<>"\']+|mailto:[^\s<>"\']+)$#i', $url)) {
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer">';
            }
        }
        return '<a>';
    }, $html) ?? '';
    return trim(preg_replace('/<(p|br|strong|b|em|i|u|ul|ol|li|blockquote|h1|h2|h3)\b[^>]*>/i', '<$1>', $html) ?? '');
}

// Saves a base64 image (resized to 1200px max) and returns its media_id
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
    $folder = __DIR__ . '/../laravel-admin-api/storage/app/public/media';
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

function valid_date(string $date): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

// LIST
if ($method === 'GET' && !$id) {
    $where = [];
    $params = [];
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(e.title LIKE ? OR e.description LIKE ? OR e.venue LIKE ? OR e.organizer LIKE ? OR ec.name LIKE ?)';
        $params = array_fill(0, 5, '%' . addcslashes($q, '%_\\') . '%');
    }
    if (!empty($_GET['category'])) {
        $where[] = 'e.category_id = ?';
        $params[] = (int) $_GET['category'];
    }
    $date = $_GET['date'] ?? '';
    if ($date === 'past') {
        $where[] = 'e.start_at < ?';
        $params[] = date('Y-m-d H:i:s');
    } elseif ($date === 'year') {
        $where[] = 'YEAR(e.start_at) = ?';
        $params[] = (int) date('Y');
    } elseif (in_array($date, ['7', '30', '90'], true)) {
        $where[] = 'DATE(e.start_at) BETWEEN ? AND ?';
        $params[] = date('Y-m-d');
        $params[] = date('Y-m-d', strtotime('+' . ((int) $date - 1) . ' days'));
    }
    $sql = EVENT_SQL . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY e.start_at, e.event_id LIMIT 100';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $events = array_map('event_json', $stmt->fetchAll());

    $status = $_GET['status'] ?? '';
    if ($status !== '') {
        $events = array_values(array_filter($events, fn($e) => event_status($e) === $status));
    }
    send_json($events);
}

// VIEW ONE
if ($method === 'GET') {
    send_json(event_json(find_event($pdo, $id)));
}

// ADD (POST) or EDIT (PUT)
if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
    $existing = $id ? find_event($pdo, $id) : null;
    $raw = file_get_contents('php://input');
    if (strlen($raw) > 8 * 1024 * 1024) {
        send_json(['message' => 'The request is too large.'], 413);
    }
    $in = json_decode($raw, true) ?: [];
    $text = fn(string $key): string => trim((string) ($in[$key] ?? ''));

    $title = $text('title');
    $categoryId = (int) $text('categoryId');
    $venue = $text('venue');
    $organizer = $text('organizer');
    $startDate = $text('startDate');
    $endDate = $text('endDate') ?: $startDate;
    $startTime = $text('startTime');
    $endTime = $text('endTime');
    $state = $text('state');

    if ($title === '' || mb_strlen($title) > 255 || mb_strlen($venue) > 255 || mb_strlen($organizer) > 255) {
        send_json(['message' => 'Title is required. Title, venue and organizer are 255 characters max.'], 422);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM event_categories WHERE category_id = ?');
    $stmt->execute([$categoryId]);
    if (!$stmt->fetch()) {
        send_json(['message' => 'Select a valid category.'], 422);
    }
    if (!valid_date($startDate) || !valid_date($endDate) || $endDate < $startDate) {
        send_json(['message' => 'Check the start and end dates.'], 422);
    }
    $timePattern = '/^(([01]\d|2[0-3]):[0-5]\d)?$/';
    if (!preg_match($timePattern, $startTime) || !preg_match($timePattern, $endTime)) {
        send_json(['message' => 'Time must be in HH:MM format.'], 422);
    }
    if ($startTime && $endTime && $startDate === $endDate && $endTime <= $startTime) {
        send_json(['message' => 'The end time must be after the start time.'], 422);
    }
    if (!in_array($state, ['draft', 'published'], true)) {
        send_json(['message' => 'Invalid state.'], 422);
    }

    // data: = new image, "" = remove, anything else = keep the old one
    $banner = $in['banner'] ?? null;
    $mediaId = $existing['cover_media_id'] ?? null;
    if ($banner === '') {
        $mediaId = null;
    } elseif (is_string($banner) && strpos($banner, 'data:') === 0) {
        $mediaId = save_image($pdo, $banner, $user['id']);
    }

    $values = [
        'title' => $title,
        'category_id' => $categoryId,
        // same as Laravel: always the first campus
        'campus_id' => $pdo->query('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1')->fetchColumn() ?: null,
        'description' => clean_html((string) ($in['description'] ?? '')),
        'venue' => $venue ?: null,
        'start_at' => "$startDate " . ($startTime ?: '00:00') . ':00',
        'end_at' => "$endDate " . ($endTime ?: '23:59') . ':00',
        'organizer' => $organizer ?: null,
        'status' => $state,
        'cover_media_id' => $mediaId,
        'updated_at' => date('Y-m-d H:i:s'),
    ];

    if (!$id) {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') ?: 'event';
        $slug = substr($slug, 0, 230);
        $check = $pdo->prepare('SELECT 1 FROM events WHERE slug = ?');
        $check->execute([$slug]);
        if ($check->fetch()) {
            $slug .= '-' . bin2hex(random_bytes(4));
        }
        $values += ['slug' => $slug, 'created_by' => $user['id'], 'created_at' => date('Y-m-d H:i:s')];
        $columns = implode(', ', array_keys($values));
        $marks = implode(', ', array_fill(0, count($values), '?'));
        $pdo->prepare("INSERT INTO events ($columns) VALUES ($marks)")->execute(array_values($values));
        $newId = (int) $pdo->lastInsertId();
    } else {
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE events SET $set WHERE event_id = ?")->execute([...array_values($values), $id]);
        $newId = $id;
    }
    send_json(event_json(find_event($pdo, $newId)), $id ? 200 : 201);
}

// DELETE
if ($method === 'DELETE' && $id) {
    find_event($pdo, $id);
    $pdo->prepare('DELETE FROM events WHERE event_id = ?')->execute([$id]);
    send_json(['deleted' => true]);
}
