<?php
// Shared content query definitions and JSON serializers (decouples route include order).

const EVENT_SQL = "SELECT e.*, ec.name AS category_name, cp.name AS campus_name
    FROM events e
    JOIN event_categories ec ON ec.category_id = e.category_id
    LEFT JOIN campuses cp ON cp.campus_id = e.campus_id";

const NEWS_SQL = "SELECT n.*, c.name AS campus_name, u.full_name AS creator_name,
    (SELECT m.category_id FROM news_category_map m WHERE m.news_id = n.news_id ORDER BY m.category_id LIMIT 1) AS category_id,
    (SELECT nc.name FROM news_category_map m JOIN news_categories nc ON nc.category_id = m.category_id
       WHERE m.news_id = n.news_id ORDER BY nc.category_id LIMIT 1) AS category_name
    FROM news n
    LEFT JOIN campuses c ON c.campus_id = n.campus_id
    LEFT JOIN users u ON u.user_id = n.created_by";

const ANN_SQL = "SELECT a.*, c.name AS campus_name, u.full_name AS creator_name, ac.name AS category_name,
    d.document_id, d.file_name, d.file_path, d.mime_type, d.file_size, d.access_level
    FROM announcements a
    LEFT JOIN campuses c ON c.campus_id = a.campus_id
    LEFT JOIN users u ON u.user_id = a.created_by
    LEFT JOIN documents d ON d.document_id = a.attachment_document_id
    LEFT JOIN announcement_categories ac ON ac.category_id = a.category_id";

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
            ? api_base_url() . 'public/media/' . $row['cover_media_id']
            : '',
    ];
}

function news_json(array $row): array
{
    return [
        'id' => (int) $row['news_id'],
        'title' => $row['title'],
        'categoryId' => (string) $row['category_id'],
        'category' => $row['category_name'] ?? '',
        'author' => $row['author_name'] ?: ($row['creator_name'] ?? ''),
        'campusId' => (string) $row['campus_id'],
        'campus' => $row['campus_name'] ?: 'All Campuses',
        'publishedAt' => $row['published_at'] ? substr($row['published_at'], 0, 10) : '',
        'status' => $row['status'],
        'shortDescription' => $row['excerpt'] ?? '',
        'content' => $row['content'] ?? '',
        'image' => $row['cover_media_id']
            ? api_base_url() . 'public/media/' . $row['cover_media_id']
            : '',
        'attachment' => null,
    ];
}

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
        if ($row['access_level'] === 'public' && in_array($row['mime_type'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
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
