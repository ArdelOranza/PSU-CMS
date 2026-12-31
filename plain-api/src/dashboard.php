<?php
declare(strict_types=1);

// Plain PHP version of DashboardController. Read-only counts for the admin dashboard.
// The database clock is used throughout so dates agree with the stored timestamps.

function showDashboard(array $user): never
{
    $year = (int) value('SELECT YEAR(CURDATE())');

    respond([
        'cards'           => dashboardCards(),
        'chart'           => ['year' => $year, 'series' => chartSeries($year)],
        'recentPublished' => recentPublished(),
        'recentActivity'  => recentActivity(),
    ]);
}

function dashboardCards(): array
{
    $count = fn (string $sql) => (int) value($sql);

    return [
        'programs'       => $count("SELECT COUNT(*) FROM programs WHERE status = 'active'"),
        'news'           => $count("SELECT COUNT(*) FROM news WHERE status = 'published'"),
        'announcements'  => $count("SELECT COUNT(*) FROM announcements WHERE status = 'published'"),
        'upcomingEvents' => $count("SELECT COUNT(*) FROM events WHERE status = 'published' AND start_at >= NOW()"),
    ];
}

/** Twelve monthly counts (Jan..Dec) per content type for the given year. */
function chartSeries(int $year): array
{
    return [
        'news'          => monthlyCounts('news', 'published_at', $year, "status = 'published'"),
        'announcements' => monthlyCounts('announcements', 'published_at', $year, "status = 'published'"),
        'events'        => monthlyCounts('events', 'published_at', $year, "status IN ('published', 'completed')"),
        'documents'     => monthlyCounts('documents', 'created_at', $year),
        'other'         => monthlyCounts('media', 'created_at', $year),
    ];
}

/** $table, $column and $where are fixed by the caller above, never request input. */
function monthlyCounts(string $table, string $column, int $year, string $where = '1 = 1'): array
{
    $rows = query(
        "SELECT MONTH($column) AS m, COUNT(*) AS c FROM $table
         WHERE $column >= ? AND $column < ? AND $where
         GROUP BY MONTH($column)",
        ["$year-01-01", ($year + 1) . '-01-01']
    )->fetchAll();

    $counts = array_fill(0, 12, 0);
    foreach ($rows as $row) {
        $counts[(int) $row['m'] - 1] = (int) $row['c'];
    }
    return $counts;
}

/** Full URL of a CMS media file, like Laravel's route('cms.media'). */
function mediaUrl(int $id): string
{
    $scheme = empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' ? 'http' : 'https';
    return "$scheme://{$_SERVER['HTTP_HOST']}/api/media/$id";
}

/** The five newest published news, announcements and events. */
function recentPublished(): array
{
    $rows = query(
        "(SELECT 'news' AS type, n.news_id AS id, n.title, n.published_at AS published_on, m.media_id
            FROM news n LEFT JOIN media m ON m.media_id = n.cover_media_id
           WHERE n.status = 'published' AND n.published_at IS NOT NULL)
         UNION ALL
         (SELECT 'announcement', a.announcement_id, a.title, a.published_at, NULL
            FROM announcements a
           WHERE a.status = 'published' AND a.published_at IS NOT NULL)
         UNION ALL
         (SELECT 'event', e.event_id, e.title, COALESCE(e.published_at, e.created_at), m.media_id
            FROM events e LEFT JOIN media m ON m.media_id = e.cover_media_id
           WHERE e.status = 'published')
         ORDER BY published_on DESC
         LIMIT 5"
    )->fetchAll();

    return array_map(fn (array $row) => [
        'type'      => $row['type'],
        'id'        => (int) $row['id'],
        'title'     => $row['title'],
        'date'      => substr((string) $row['published_on'], 0, 10),
        'thumbnail' => $row['media_id'] ? mediaUrl((int) $row['media_id']) : null,
    ], $rows);
}

/**
 * The five newest row changes across the main content tables. The database does not
 * record who edited a row, so the person shown is the one who created it.
 */
function recentActivity(): array
{
    // table => [title, kind, creator column, status column, timestamp column]
    $sources = [
        'news'          => ['t.title', 'news', 't.created_by', 't.status', 't.updated_at'],
        'announcements' => ['t.title', 'announcement', 't.created_by', 't.status', 't.updated_at'],
        'events'        => ['t.title', 'event', 't.created_by', 't.status', 't.updated_at'],
        'faculty_staff' => ["TRIM(CONCAT_WS(' ', NULLIF(t.first_name, ''), NULLIF(t.middle_name, ''), NULLIF(t.last_name, '')))",
                            'personnel', 'NULL', 't.status', 't.updated_at'],
        'documents'     => ['COALESCE(t.title, t.file_name)', 'document', 't.created_by', 'NULL', 't.created_at'],
    ];

    $selects = [];
    foreach ($sources as $table => [$title, $kind, $actor, $status, $time]) {
        $edited = $time === 't.updated_at' ? 'TIMESTAMPDIFF(SECOND, t.created_at, t.updated_at)' : '0';
        $selects[] = "(SELECT '$kind' AS kind, $title AS title, u.full_name AS actor, $status AS status,
                              $time AS ts, $edited AS edited_after,
                              TIMESTAMPDIFF(SECOND, $time, NOW()) AS age_seconds, DATE($time) AS day
                         FROM $table t LEFT JOIN users u ON u.user_id = $actor)";
    }
    $rows = query(implode(' UNION ALL ', $selects) . ' ORDER BY ts DESC LIMIT 5')->fetchAll();

    return array_map(fn (array $row) => [
        'user'       => $row['actor'],
        'activity'   => activityLabel($row),
        'content'    => $row['title'],
        'ageSeconds' => max(0, (int) $row['age_seconds']),
        'date'       => $row['day'],
    ], $rows);
}

function activityLabel(array $row): string
{
    if ($row['kind'] === 'document') {
        return 'Uploaded document';
    }
    $verb = (int) $row['edited_after'] > 1 ? 'Edited' : ($row['status'] === 'published' ? 'Published' : 'Added');
    return "$verb {$row['kind']}";
}
