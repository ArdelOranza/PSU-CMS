<?php
declare(strict_types=1);

// Record lists shared by the public pages and (later) the CMS screens.
// Taken from the read functions in CmsContentController.
// URLs here are the CMS ones; public.php swaps in the public ones.

const PAGE_SIZE = 100;

/**
 * One page of a list (?page=2, ...). X-Next-Page tells the caller there is more.
 * Public search sets $GLOBALS['wholeList'] because it must look through everything.
 */
function pageRows(string $sql, array $params = []): array
{
    if (!empty($GLOBALS['wholeList'])) {
        return query($sql, $params)->fetchAll();
    }
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 1;
    $rows = query($sql . ' LIMIT ' . (PAGE_SIZE + 1) . ' OFFSET ' . (($page - 1) * PAGE_SIZE), $params)->fetchAll();
    if (count($rows) > PAGE_SIZE) {
        array_pop($rows);
        header('X-Next-Page: ' . ($page + 1));
    }
    return $rows;
}

function baseUrl(): string
{
    $scheme = empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off' ? 'http' : 'https';
    return "$scheme://{$_SERVER['HTTP_HOST']}";
}

/**
 * SQL condition on media "m": true while something the public can see today uses the image.
 * Every other image, including a new or removed one, is for signed-in staff only.
 */
function publicMediaRule(): string
{
    $today = db()->quote(date('Y-m-d'));

    return "(EXISTS (SELECT 1 FROM news n WHERE n.cover_media_id = m.media_id AND n.status = 'published'
                    AND (n.published_at IS NULL OR DATE(n.published_at) <= $today))
        OR EXISTS (SELECT 1 FROM events e WHERE e.cover_media_id = m.media_id AND e.status = 'published')
        OR EXISTS (SELECT 1 FROM faculty_staff f WHERE f.photo_media_id = m.media_id AND f.status = 'active')
        OR EXISTS (SELECT 1 FROM colleges c WHERE (c.logo_media_id = m.media_id OR c.header_media_id = m.media_id)
                   AND c.status = 'active')
        OR EXISTS (SELECT 1 FROM homepage_section_items i JOIN homepage_sections s ON s.section_id = i.section_id
                   WHERE i.media_id = m.media_id AND s.is_visible = 1 AND s.campus_id IS NULL)
        OR EXISTS (SELECT 1 FROM site_settings t WHERE t.setting_key = 'logo_media_id'
                   AND t.setting_value = m.media_id))";
}

function isPublicImage(int $id): bool
{
    return (bool) value('SELECT 1 FROM media m WHERE m.media_id = ? AND ' . publicMediaRule(), [$id]);
}

/** Image address for a media id (the signed-in one if the image is not public), or '' if there is no file. */
function imageUrl(mixed $id): string
{
    if (!$id) {
        return '';
    }
    $path = value('SELECT file_path FROM media WHERE media_id = ?', [(int) $id]);
    if ($path === false || !storedFile((string) $path)) {
        return '';
    }
    return baseUrl() . (isPublicImage((int) $id) ? '/api/public/media/' : '/api/media/') . (int) $id;
}

function documentUrl(int $id, ?string $path): string
{
    return storedFile((string) $path) ? baseUrl() . "/api/documents/$id" : '';
}

function datePart(?string $value): string
{
    return $value ? substr($value, 0, 10) : '';
}

/** Add "column LIKE term" over several columns. */
function likeAny(array $columns, string $text, array &$where, array &$params): void
{
    $term = '%' . addcslashes($text, '\\%_') . '%';
    $where[] = '(' . implode(' OR ', array_map(fn ($c) => "$c LIKE ?", $columns)) . ')';
    array_push($params, ...array_fill(0, count($columns), $term));
}

function whereSql(array $where): string
{
    return $where ? ' WHERE ' . implode(' AND ', $where) : '';
}

function publishedNews(): array
{
    // Hidden until the publish date.
    return array_map('newsJson', newsRows(
        ["n.status = 'published'", '(n.published_at IS NULL OR DATE(n.published_at) <= ?)'], [date('Y-m-d')]));
}

/** $where and $params are built by the caller. */
function newsRows(array $where, array $params = []): array
{
    $category = 'FROM news_category_map ncm JOIN news_categories nc ON nc.category_id = ncm.category_id
                 WHERE ncm.news_id = n.news_id ORDER BY nc.category_id LIMIT 1';
    return pageRows(
        "SELECT n.news_id AS id, n.title, n.author_name, u.full_name AS creator_name, n.excerpt AS summary,
                n.content, n.status, n.published_at, n.campus_id, c.name AS campus_name, n.cover_media_id,
                (SELECT nc.category_id $category) AS category_id,
                (SELECT nc.name $category) AS category_name,
                (SELECT ca.document_id FROM content_attachments ca WHERE ca.news_id = n.news_id
                  ORDER BY ca.attachment_id LIMIT 1) AS attachment_document_id
         FROM news n
         LEFT JOIN campuses c ON c.campus_id = n.campus_id
         LEFT JOIN users u ON u.user_id = n.created_by"
        . whereSql($where) . ' ORDER BY n.published_at DESC, n.news_id DESC',
        $params
    );
}

function newsJson(array $row): array
{
    $attachment = null;
    if ($row['attachment_document_id']) {
        $doc = query(
            'SELECT document_id, file_name, file_size, mime_type, file_path, download_count
             FROM documents WHERE document_id = ?',
            [(int) $row['attachment_document_id']]
        )->fetch();
        if ($doc) {
            $attachment = [
                'id'            => (int) $doc['document_id'],
                'name'          => $doc['file_name'],
                'size'          => (int) ($doc['file_size'] ?? 0),
                'type'          => $doc['mime_type'] ?? '',
                'downloadCount' => (int) ($doc['download_count'] ?? 0),
                'url'           => documentUrl((int) $doc['document_id'], $doc['file_path']),
            ];
        }
    }

    return [
        'id'               => (int) $row['id'],
        'title'            => $row['title'],
        'categoryId'       => (string) ($row['category_id'] ?? ''),
        'category'         => $row['category_name'] ?? '',
        'author'           => $row['author_name'] ?: ($row['creator_name'] ?? ''),
        'campusId'         => (string) ($row['campus_id'] ?? ''),
        'campus'           => $row['campus_name'] ?: 'All Campuses',
        'publishedAt'      => datePart($row['published_at']),
        'status'           => $row['status'],
        'shortDescription' => $row['summary'] ?? '',
        'content'          => $row['content'] ?? '',
        'image'            => imageUrl($row['cover_media_id']),
        'attachment'       => $attachment,
    ];
}

function publishedAnnouncements(): array
{
    $today = date('Y-m-d');
    return array_map('announcementJson', announcementRows(
        ["a.status = 'published'", '(a.published_at IS NULL OR DATE(a.published_at) <= ?)',
         '(a.expires_at IS NULL OR DATE(a.expires_at) >= ?)'], [$today, $today]));
}

/** $where and $params are built by the caller. */
function announcementRows(array $where, array $params = []): array
{
    return pageRows(
        "SELECT a.announcement_id AS id, a.title, a.content, a.priority, a.expires_at, a.status, a.published_at,
                a.campus_id, c.name AS campus_name, u.full_name AS author_name, d.document_id, d.file_name,
                d.file_path, d.mime_type, d.file_size, d.access_level, a.category_id, ac.name AS category_name
         FROM announcements a
         LEFT JOIN campuses c ON c.campus_id = a.campus_id
         LEFT JOIN users u ON u.user_id = a.created_by
         LEFT JOIN documents d ON d.document_id = a.attachment_document_id
         LEFT JOIN announcement_categories ac ON ac.category_id = a.category_id"
        . whereSql($where) . ' ORDER BY a.published_at DESC, a.announcement_id DESC',
        $params
    );
}

function announcementJson(array $row): array
{
    $attachment = null;
    $banner = '';
    if ($row['document_id']) {
        $id = (int) $row['document_id'];
        $attachment = [
            'name' => $row['file_name'],
            'id'   => $id,
            'size' => (int) ($row['file_size'] ?? 0),
            'type' => $row['mime_type'] ?? '',
            'url'  => documentUrl($id, $row['file_path']),
        ];
        if (isCurrent((string) $row['status'], $row['published_at'], $row['expires_at']) && in_array((string) $row['mime_type'], INLINE_IMAGE_TYPES, true)
            && $attachment['url'] !== '') {
            $banner = baseUrl() . "/api/public/documents/$id?download=0";
        }
    }

    return [
        'id'          => (int) $row['id'],
        'title'       => $row['title'],
        'categoryId'  => (string) ($row['category_id'] ?? ''),
        'category'    => $row['category_name'] ?? '',
        'author'      => $row['author_name'] ?? '',
        'campusId'    => (string) ($row['campus_id'] ?? ''),
        'campus'      => $row['campus_name'] ?: 'All Campuses',
        'priority'    => $row['priority'],
        'publishedAt' => datePart($row['published_at']),
        'expiresAt'   => datePart($row['expires_at']),
        'status'      => $row['status'],
        'content'     => $row['content'],
        'attachment'  => $attachment,
        'banner'      => $banner,
    ];
}

function publishedEvents(): array
{
    return array_map('eventJson', eventRows(["e.status = 'published'"]));
}

/** $where and $params are built by the caller. */
function eventRows(array $where, array $params = []): array
{
    return pageRows(
        'SELECT e.event_id AS id, e.title, e.description, e.category_id AS categoryId, ec.name AS categoryName,
                cp.name AS campus, e.venue, e.start_at, e.end_at, e.organizer, e.status, e.cover_media_id
         FROM events e
         JOIN event_categories ec ON ec.category_id = e.category_id
         LEFT JOIN campuses cp ON cp.campus_id = e.campus_id'
        . whereSql($where) . ' ORDER BY e.start_at, e.event_id',
        $params
    );
}

function eventJson(array $row): array
{
    $start = (string) $row['start_at'];
    $end = $row['end_at'];

    return [
        'id'           => (int) $row['id'],
        'title'        => $row['title'],
        'categoryId'   => (string) $row['categoryId'],
        'categoryName' => $row['categoryName'],
        'description'  => $row['description'] ?? '',
        'campus'       => $row['campus'] ?? '',
        'venue'        => $row['venue'] ?? '',
        'startDate'    => datePart($start),
        'endDate'      => datePart($end ?: $start),
        'startTime'    => substr($start, 11, 5),
        'endTime'      => $end ? substr($end, 11, 5) : '',
        'organizer'    => $row['organizer'] ?? '',
        'state'        => in_array($row['status'], ['completed', 'cancelled', 'archived', 'published'], true)
            ? $row['status'] : 'draft',
        'banner'       => imageUrl($row['cover_media_id']),
    ];
}

const FACULTY_SELECT = 'SELECT f.faculty_id AS id, f.first_name AS firstName, f.middle_name AS middleName,
        f.last_name AS lastName, f.position, f.campus_id AS campusId, f.department_id AS departmentId,
        d.name AS department, d.college_id AS collegeId, c.name AS college, cp.name AS campus, f.email,
        f.contact_number AS contactNumber, f.educational_background AS education, f.biography,
        f.biography AS summary, f.status, f.photo_media_id AS photoMediaId
    FROM faculty_staff f
    LEFT JOIN departments d ON d.department_id = f.department_id
    LEFT JOIN colleges c ON c.college_id = d.college_id
    LEFT JOIN campuses cp ON cp.campus_id = f.campus_id';

function facultyJson(array $row): array
{
    $parts = array_map(fn ($p) => trim((string) $p), [$row['firstName'], $row['middleName'], $row['lastName']]);
    $row['name'] = implode(' ', array_filter($parts, fn ($p) => $p !== ''));
    $row['photoUrl'] = imageUrl($row['photoMediaId']);
    return $row;
}

/** $filters: q, college, department, status (already validated). */
function facultyList(array $filters): array
{
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        foreach (preg_split('/\s+/', $filters['q'], -1, PREG_SPLIT_NO_EMPTY) as $word) {
            likeAny(['f.first_name', 'f.middle_name', 'f.last_name', 'f.position', 'f.email',
                     'f.biography', 'd.name', 'c.name'], $word, $where, $params);
        }
    }
    foreach (['college' => 'd.college_id', 'department' => 'f.department_id', 'status' => 'f.status'] as $key => $column) {
        if (!empty($filters[$key])) {
            $where[] = "$column = ?";
            $params[] = $filters[$key];
        }
    }
    $rows = pageRows(FACULTY_SELECT . whereSql($where) . ' ORDER BY f.last_name, f.faculty_id', $params);

    return array_map('facultyJson', $rows);
}

/** Is an announcement visible to the public today? */
function isCurrent(string $status, ?string $publishedAt, ?string $expiresAt): bool
{
    $today = date('Y-m-d');
    return $status === 'published'
        && (!$publishedAt || datePart($publishedAt) <= $today)
        && (!$expiresAt || datePart($expiresAt) >= $today);
}

/**
 * SQL conditions on documents "d". An attachment follows the item it belongs to:
 * anyone may open it while that item is published, and it is hidden otherwise.
 * A document that is not attached to anything follows its own access level.
 * Returns [attached to something, attached to a published item, open to the public].
 */
function documentRules(): array
{
    $today = db()->quote(date('Y-m-d'));
    $current = "a.status = 'published' AND (a.published_at IS NULL OR DATE(a.published_at) <= $today)
                AND (a.expires_at IS NULL OR DATE(a.expires_at) >= $today)";
    $attached = '(EXISTS (SELECT 1 FROM announcements a WHERE a.attachment_document_id = d.document_id)
        OR EXISTS (SELECT 1 FROM content_attachments ca WHERE ca.document_id = d.document_id))';
    $published = "(EXISTS (SELECT 1 FROM announcements a WHERE a.attachment_document_id = d.document_id AND $current)
        OR EXISTS (SELECT 1 FROM content_attachments ca JOIN announcements a ON a.announcement_id = ca.announcement_id
                   WHERE ca.document_id = d.document_id AND $current)
        OR EXISTS (SELECT 1 FROM content_attachments ca JOIN news n ON n.news_id = ca.news_id
                   WHERE ca.document_id = d.document_id AND n.status = 'published'
                   AND (n.published_at IS NULL OR DATE(n.published_at) <= $today))
        OR EXISTS (SELECT 1 FROM content_attachments ca JOIN pages p ON p.page_id = ca.page_id
                   WHERE ca.document_id = d.document_id AND p.status = 'published'))";

    return [$attached, $published, "($published OR (d.access_level = 'public' AND NOT $attached))"];
}

/** $filters: q, category (already validated); publicView for the public website. */
function documentList(array $filters): array
{
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny(['d.title', 'd.file_name', 'd.description'], $filters['q'], $where, $params);
    }
    if (!empty($filters['category'])) {
        $where[] = 'd.category_id = ?';
        $params[] = $filters['category'];
    }
    if (!empty($filters['id'])) {
        $where[] = 'd.document_id = ?';
        $params[] = $filters['id'];
    }
    $access = 'd.access_level';
    if (!empty($filters['publicView'])) {
        // Private library files stay listed as "Staff only"; unpublished attachments are left out.
        [$attached, $published, $open] = documentRules();
        $where[] = "(NOT $attached OR $published)";
        // A file uploaded as an attachment and since removed is not named either.
        $where[] = "NOT (COALESCE(d.file_path, '') LIKE 'private/attachments/%'
                    AND d.access_level = 'private' AND NOT $attached)";
        $access = "CASE WHEN $open THEN 'public' ELSE 'private' END";
    }
    $live = documentRules()[1];
    $rows = pageRows(
        'SELECT d.document_id, d.title, d.file_name, d.mime_type, d.file_size, d.file_path, d.created_at,
                d.category_id, c.name AS category_name, d.description, ' . $access . ' AS access_level,
                d.download_count, u.full_name AS uploaded_by,
                ' . $live . ' AS is_live
         FROM documents d
         LEFT JOIN document_categories c ON c.category_id = d.category_id
         LEFT JOIN users u ON u.user_id = d.created_by'
        . whereSql($where) . ' ORDER BY d.document_id DESC',
        $params
    );

    return array_map(fn (array $row) => [
        'id'            => (int) $row['document_id'],
        'title'         => $row['title'] ?? '',
        'fileName'      => $row['file_name'],
        'mimeType'      => $row['mime_type'],
        'fileSize'      => $row['file_size'] === null ? null : (int) $row['file_size'],
        'categoryId'    => $row['category_id'] === null ? null : (int) $row['category_id'],
        'categoryName'  => $row['category_name'] ?? 'Uncategorized',
        'description'   => $row['description'] ?? '',
        'accessLevel'   => $row['access_level'],
        'publicAsAttachment' => (bool) $row['is_live'],
        'downloadCount' => (int) ($row['download_count'] ?? 0),
        'uploadedBy'    => $row['uploaded_by'] ?? '',
        'createdAt'     => $row['created_at'],
        'available'     => storedFile((string) $row['file_path']) !== null,
        'url'           => baseUrl() . '/api/documents/' . (int) $row['document_id'],
    ], $rows);
}

/** $filters: q (already validated). */
function mediaList(array $filters): array
{
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny(['file_name', 'title', 'alt_text', 'caption'], $filters['q'], $where, $params);
    }
    if (!empty($filters['id'])) {
        $where[] = 'media_id = ?';
        $params[] = $filters['id'];
    }
    if (!empty($filters['imagesOnly'])) {
        $where[] = 'mime_type IN (' . implode(', ', array_map([db(), 'quote'], INLINE_IMAGE_TYPES)) . ')';
        $where[] = publicMediaRule();
    }
    $rows = pageRows(
        'SELECT media_id, file_name, mime_type, file_size, title, alt_text, caption, description, file_path,
                created_at FROM media m' . whereSql($where) . ' ORDER BY media_id DESC',
        $params
    );

    return array_map(fn (array $row) => [
        'id'          => (int) $row['media_id'],
        'fileName'    => $row['file_name'],
        'title'       => $row['title'] ?? '',
        'mimeType'    => $row['mime_type'],
        'fileSize'    => $row['file_size'] === null ? null : (int) $row['file_size'],
        'altText'     => $row['alt_text'] ?? '',
        'caption'     => $row['caption'] ?? '',
        'description' => $row['description'] ?? '',
        'createdAt'   => $row['created_at'],
        'available'   => storedFile((string) $row['file_path']) !== null,
        'url'         => imageUrl($row['media_id']),
    ], $rows);
}
