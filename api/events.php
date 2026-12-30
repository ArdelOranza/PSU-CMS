<?php
// Events: list, view, add, edit, delete. Included by index.php after helpers & auth.php

if (!preg_match('#^/api/events(?:/(\d+))?$#', $path, $m)) {
    return;
}
$id = isset($m[1]) ? (int) $m[1] : null;
$user = require_user($pdo);
require_role($user, $method === 'DELETE' ? ['admin', 'editor'] : ['admin', 'editor', 'author']);
if ($method !== 'GET') {
    check_csrf_header();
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
    if ($state === 'published') {
        require_role($user, ['admin', 'editor']);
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
