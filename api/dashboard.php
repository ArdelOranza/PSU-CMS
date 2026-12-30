<?php
// Dashboard: counts, monthly chart, latest published and recent activity (read only)

if ($method !== 'GET' || $path !== '/api/dashboard') {
    return;
}
$user = require_user($pdo);
if (!in_array($user['role'], ['admin', 'editor', 'author'], true)) {
    send_json(['message' => 'You do not have permission for this action.'], 403);
}

$count = fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$year = $count('SELECT YEAR(CURDATE())');

// Jan..Dec counts. All arguments are written here, never from user input
$monthly = function (string $table, string $column, string $extra = '') use ($pdo, $year): array {
    $months = array_fill(0, 12, 0);
    $rows = $pdo->query("SELECT MONTH($column) AS m, COUNT(*) AS c FROM $table
        WHERE $column >= '$year-01-01' AND $column < '" . ($year + 1) . "-01-01' $extra
        GROUP BY MONTH($column)");
    foreach ($rows as $row) {
        $months[$row['m'] - 1] = (int) $row['c'];
    }
    return $months;
};

$published = $pdo->query(
    "(SELECT 'news' AS type, news_id AS id, title, published_at AS published_on, cover_media_id AS media_id
        FROM news WHERE status = 'published' AND published_at IS NOT NULL)
     UNION ALL
     (SELECT 'announcement', announcement_id, title, published_at, NULL
        FROM announcements WHERE status = 'published' AND published_at IS NOT NULL)
     UNION ALL
     (SELECT 'event', event_id, title, COALESCE(published_at, created_at), cover_media_id
        FROM events WHERE status = 'published')
     ORDER BY published_on DESC LIMIT 5"
)->fetchAll();

$recentPublished = array_map(fn($row) => [
    'type' => $row['type'],
    'id' => (int) $row['id'],
    'title' => $row['title'],
    'date' => substr((string) $row['published_on'], 0, 10),
    'thumbnail' => $row['media_id']
        ? 'http://' . $_SERVER['HTTP_HOST'] . '/api/public/media/' . $row['media_id']
        : null,
], $published);

// table, title, kind, creator column, status column, time column
$sources = [
    ['news', 't.title', 'news', 't.created_by', 't.status', 't.updated_at'],
    ['announcements', 't.title', 'announcement', 't.created_by', 't.status', 't.updated_at'],
    ['events', 't.title', 'event', 't.created_by', 't.status', 't.updated_at'],
    ['faculty_staff', "TRIM(CONCAT_WS(' ', NULLIF(t.first_name, ''), NULLIF(t.middle_name, ''), NULLIF(t.last_name, '')))",
        'personnel', 'NULL', 't.status', 't.updated_at'],
    ['documents', 'COALESCE(t.title, t.file_name)', 'document', 't.created_by', 'NULL', 't.created_at'],
];
$parts = [];
foreach ($sources as [$table, $title, $kind, $creator, $status, $time]) {
    $edited = $time === 't.updated_at' ? 'TIMESTAMPDIFF(SECOND, t.created_at, t.updated_at)' : '0';
    $parts[] = "(SELECT '$kind' AS kind, $title AS title, u.full_name AS actor, $status AS status,
        $time AS ts, $edited AS edited_after, TIMESTAMPDIFF(SECOND, $time, NOW()) AS age_seconds,
        DATE($time) AS day FROM $table t LEFT JOIN users u ON u.user_id = $creator)";
}
$activity = $pdo->query(implode(' UNION ALL ', $parts) . ' ORDER BY ts DESC LIMIT 5')->fetchAll();

$recentActivity = array_map(function ($row) {
    if ($row['kind'] === 'document') {
        $label = 'Uploaded document';
    } else {
        $verb = $row['edited_after'] > 1 ? 'Edited' : ($row['status'] === 'published' ? 'Published' : 'Added');
        $label = "$verb {$row['kind']}";
    }
    return [
        'user' => $row['actor'],
        'activity' => $label,
        'content' => $row['title'],
        'ageSeconds' => max(0, (int) $row['age_seconds']),
        'date' => $row['day'],
    ];
}, $activity);

send_json([
    'cards' => [
        'programs' => $count("SELECT COUNT(*) FROM programs WHERE status = 'active'"),
        'news' => $count("SELECT COUNT(*) FROM news WHERE status = 'published'"),
        'announcements' => $count("SELECT COUNT(*) FROM announcements WHERE status = 'published'"),
        'upcomingEvents' => $count("SELECT COUNT(*) FROM events WHERE status = 'published' AND start_at >= NOW()"),
    ],
    'chart' => ['year' => $year, 'series' => [
        'news' => $monthly('news', 'published_at', "AND status = 'published'"),
        'announcements' => $monthly('announcements', 'published_at', "AND status = 'published'"),
        'events' => $monthly('events', 'published_at', "AND status IN ('published', 'completed')"),
        'documents' => $monthly('documents', 'created_at'),
        'other' => $monthly('media', 'created_at'),
    ]],
    'recentPublished' => $recentPublished,
    'recentActivity' => $recentActivity,
]);
