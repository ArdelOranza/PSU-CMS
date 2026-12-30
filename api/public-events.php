<?php
$rows = $pdo->query(
    "SELECT e.*, ec.name AS category_name, cp.name AS campus_name
     FROM events e
     JOIN event_categories ec ON ec.category_id = e.category_id
     LEFT JOIN campuses cp ON cp.campus_id = e.campus_id
     WHERE e.status = 'published'
     ORDER BY e.start_at, e.event_id
     LIMIT 100"
)->fetchAll();

$events = [];
foreach ($rows as $row) {
    $start = strtotime($row['start_at']);
    $end = $row['end_at'] ? strtotime($row['end_at']) : null;

    // Same key names as eventJson() in Laravel, so the UI does not change
    $events[] = [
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
        'state' => 'published',
        'banner' => $row['cover_media_id']
            ? 'http://' . $_SERVER['HTTP_HOST'] . '/api/public/media/' . $row['cover_media_id']
            : '',
    ];
}
send_json($events);
