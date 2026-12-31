<?php
declare(strict_types=1);

// Step 9, part 3: news and announcements from CmsContentController.
// The read queries and JSON shapes are in content.php.

// Shared checks

function dateError(string $label, mixed $value): ?string
{
    if ($value === null) {
        return null;
    }
    $parts = is_string($value) && strtotime($value) !== false ? date_parse($value) : null;
    return $parts && checkdate((int) $parts['month'], (int) $parts['day'], (int) $parts['year'])
        ? null : "The $label field must be a valid date.";
}

function optionalIdError(string $label, mixed $value, string $table, string $idColumn): ?string
{
    return $value === null || rowExists($table, $idColumn, $value) ? null : "The selected $label is invalid.";
}

function choiceError(string $label, mixed $value, array $choices): ?string
{
    if ($value === null) {
        return "The $label field is required.";
    }
    return in_array($value, $choices, true) ? null : "The selected $label is invalid.";
}

/** The date typed in the form, or now when publishing without one. */
function publishedAt(?string $value, string $status): ?string
{
    if ($value !== null) {
        return date('Y-m-d H:i:s', strtotime($value));
    }
    return $status === 'published' ? now() : null;
}

/** The ?date= filter: the last 7, 30 or 90 days, or this year. */
function datePreset(?string $preset, string $column, array &$where, array &$params): void
{
    if ($preset === null) {
        return;
    }
    if ($preset === 'year') {
        $where[] = "YEAR($column) = ?";
        $params[] = (int) date('Y');
        return;
    }
    $where[] = "DATE($column) BETWEEN ? AND ?";
    array_push($params, date('Y-m-d', strtotime('-' . ((int) $preset - 1) . ' days')), date('Y-m-d'));
}

const CONTENT_STATUSES = ['draft', 'published', 'archived'];
const PRIORITIES = ['low', 'normal', 'high', 'urgent'];
const DATE_PRESETS = ['in' => ['7', '30', '90', 'year']];

/**
 * The current image id, or null if the form sent the field empty ("Remove").
 * An image whose file is missing also shows as empty in the form, so that one is kept.
 */
function keptImage(mixed $currentId, string $field, mixed $sent): mixed
{
    $removed = array_key_exists($field, input()) && $sent === null && imageUrl($currentId) !== '';
    return $removed ? null : $currentId;
}

// News

function listNews(array $user): never
{
    $filters = filters([
        'q' => 'text',
        'category' => ['news_categories', 'category_id'],
        'status' => ['in' => CONTENT_STATUSES],
        'campus' => ['campuses', 'campus_id'],
        'date' => DATE_PRESETS,
    ]);
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        $term = '%' . addcslashes($filters['q'], '\\%_') . '%';
        $where[] = '(n.title LIKE ? OR n.author_name LIKE ? OR n.excerpt LIKE ? OR n.content LIKE ? OR c.name LIKE ?
            OR EXISTS (SELECT 1 FROM news_category_map m JOIN news_categories k ON k.category_id = m.category_id
                       WHERE m.news_id = n.news_id AND k.name LIKE ?))';
        array_push($params, ...array_fill(0, 6, $term));
    }
    if (!empty($filters['category'])) {
        $where[] = 'EXISTS (SELECT 1 FROM news_category_map m WHERE m.news_id = n.news_id AND m.category_id = ?)';
        $params[] = (int) $filters['category'];
    }
    if (!empty($filters['status'])) {
        $where[] = 'n.status = ?';
        $params[] = $filters['status'];
    }
    if (!empty($filters['campus'])) {
        $where[] = '(n.campus_id IS NULL OR n.campus_id = ?)';
        $params[] = (int) $filters['campus'];
    }
    datePreset($filters['date'] ?? null, 'n.published_at', $where, $params);

    respond(array_map('newsJson', newsRows($where, $params)));
}

function findNews(int $id): array
{
    $row = newsRows(['n.news_id = ?'], [$id])[0] ?? fail(404, 'News article not found.');
    // Laravel leaves the attachment out of single records.
    $row['attachment_document_id'] = null;
    return $row;
}

function showNews(array $user, int $id): never
{
    respond(newsJson(findNews($id)));
}

function saveNews(array $user, ?int $id = null): never
{
    limitAuthor($user, 'news', 'news_id', $id, clean(input()['status'] ?? null));
    $existing = $id === null ? null
        : (query('SELECT cover_media_id FROM news WHERE news_id = ?', [$id])->fetch()
            ?: fail(404, 'News article not found.'));
    $data = cleanInput('title', 'categoryId', 'campusId', 'author', 'publishedAt', 'shortDescription',
        'content', 'status', 'image');
    // shortDescription matches the excerpt column, which holds 500 characters.
    stopIfInvalid([
        'title' => textError('title', $data['title'], 255),
        'categoryId' => requiredIdError('category id', $data['categoryId'], 'news_categories', 'category_id'),
        'campusId' => optionalIdError('campus id', $data['campusId'], 'campuses', 'campus_id'),
        'author' => optionalText('author', $data['author'], 150),
        'publishedAt' => dateError('published at', $data['publishedAt']),
        'shortDescription' => optionalText('short description', $data['shortDescription'], 500),
        'content' => optionalText('content', $data['content'], 2000000),
        'status' => choiceError('status', $data['status'], CONTENT_STATUSES),
        'image' => optionalText('image', $data['image'], 7500000),
    ]);

    // A new data: image replaces the cover; an empty one removes it.
    $imageId = keptImage($existing['cover_media_id'] ?? null, 'image', $data['image']);
    $newFile = null;
    db()->beginTransaction();
    try {
        if (str_starts_with((string) $data['image'], 'data:')) {
            [$imageId, $newFile] = storeImage($data['image'], (int) $user['user_id']);
        }
        $values = [
            'title' => $data['title'],
            'author_name' => $data['author'] ?? $user['full_name'],
            'excerpt' => $data['shortDescription'],
            'content' => sanitizeRichText($data['content'] ?? '', true),
            'status' => $data['status'],
            'published_at' => publishedAt($data['publishedAt'], $data['status']),
            'campus_id' => $data['campusId'],
            'cover_media_id' => $imageId,
            'updated_at' => now(),
        ];
        if ($id === null) {
            $values += ['created_by' => $user['user_id'],
                        'slug' => uniqueSlug('news', $data['title'], 0, 'news_id', 243), 'created_at' => now()];
        }
        $savedId = saveRow('news', 'news_id', $values, $id);
        query('DELETE FROM news_category_map WHERE news_id = ?', [$savedId]);
        query('INSERT INTO news_category_map (news_id, category_id) VALUES (?, ?)',
            [$savedId, (int) $data['categoryId']]);
        db()->commit();
    } catch (Throwable $e) {
        if ($newFile) {
            unlink($newFile);
        }
        throw $e;
    }
    respond(newsJson(findNews($savedId)), $id === null ? 201 : 200);
}

function addNews(array $user): never { saveNews($user); }
function updateNews(array $user, int $id): never { saveNews($user, $id); }

function deleteNews(array $user, int $id): never
{
    findNews($id);
    limitAuthor($user, 'news', 'news_id', $id);
    query('DELETE FROM news WHERE news_id = ?', [$id]);
    respond(['deleted' => true]);
}

// Announcements

function listAnnouncements(array $user): never
{
    $filters = filters([
        'q' => 'text',
        'category' => ['announcement_categories', 'category_id'],
        'status' => ['in' => [...CONTENT_STATUSES, 'expired']],
        'campus' => ['campuses', 'campus_id'],
        'priority' => ['in' => PRIORITIES],
        'date' => DATE_PRESETS,
    ]);
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny(['a.title', 'a.content', 'u.full_name', 'c.name', 'ac.name'], $filters['q'], $where, $params);
    }
    if (!empty($filters['category'])) {
        $where[] = 'a.category_id = ?';
        $params[] = (int) $filters['category'];
    }
    if (($filters['status'] ?? null) === 'expired') {
        // "Expired" is not stored: it is a published item past its end date.
        $where[] = "a.status = 'published' AND a.expires_at IS NOT NULL AND a.expires_at < ?";
        $params[] = now();
    } elseif (!empty($filters['status'])) {
        $where[] = 'a.status = ?';
        $params[] = $filters['status'];
    }
    if (!empty($filters['campus'])) {
        $where[] = '(a.campus_id IS NULL OR a.campus_id = ?)';
        $params[] = (int) $filters['campus'];
    }
    if (!empty($filters['priority'])) {
        $where[] = 'a.priority = ?';
        $params[] = $filters['priority'];
    }
    datePreset($filters['date'] ?? null, 'a.published_at', $where, $params);

    respond(array_map('announcementJson', announcementRows($where, $params)));
}

function findAnnouncement(int $id): array
{
    return announcementRows(['a.announcement_id = ?'], [$id])[0] ?? fail(404, 'Announcement not found.');
}

function showAnnouncement(array $user, int $id): never
{
    respond(announcementJson(findAnnouncement($id)));
}

/** Errors for the optional attachment object, keyed like "attachment.name". */
function attachmentErrors(mixed $attachment): array
{
    if ($attachment === null) {
        return [];
    }
    if (!is_array($attachment)) {
        return ['attachment' => 'The attachment field must be an array.'];
    }
    $errors = [
        'attachment.name' => optionalText('attachment name', $attachment['name'], 255),
        'attachment.type' => optionalText('attachment type', $attachment['type'], 100),
        'attachment.data' => optionalText('attachment data', $attachment['data'], ATTACHMENT_MAX_CHARS),
        'attachment.id' => optionalIdError('attachment id', $attachment['id'], 'documents', 'document_id'),
        'attachment.url' => optionalText('attachment url', $attachment['url'], 2000),
    ];
    $size = $attachment['size'];
    if ($size !== null && (filter_var($size, FILTER_VALIDATE_INT) === false || $size < 0 || $size > 12288000)) {
        $errors['attachment.size'] = 'The attachment size must be a number from 0 to 12288000.';
    }
    if (!$errors['attachment.url'] && $attachment['url'] !== null
        && !filter_var($attachment['url'], FILTER_VALIDATE_URL)) {
        $errors['attachment.url'] = 'The attachment url field must be a valid URL.';
    }
    return $errors;
}

function saveAnnouncement(array $user, ?int $id = null): never
{
    limitAuthor($user, 'announcements', 'announcement_id', $id, clean(input()['status'] ?? null));
    $existing = $id === null ? null
        : (query('SELECT attachment_document_id FROM announcements WHERE announcement_id = ?', [$id])->fetch()
            ?: fail(404, 'Announcement not found.'));
    $data = cleanInput('title', 'categoryId', 'campusId', 'priority', 'publishedAt', 'expiresAt',
        'content', 'status', 'attachment');
    $attachment = $data['attachment'];
    if (is_array($attachment)) {
        $fields = [];
        foreach (['name', 'size', 'type', 'data', 'id', 'url'] as $name) {
            $fields[$name] = clean($attachment[$name] ?? null);
        }
        // An empty object means no attachment.
        $attachment = $attachment ? $fields : null;
    }

    $errors = [
        'title' => textError('title', $data['title'], 255),
        'categoryId' => requiredIdError('category id', $data['categoryId'], 'announcement_categories', 'category_id'),
        'campusId' => optionalIdError('campus id', $data['campusId'], 'campuses', 'campus_id'),
        'priority' => choiceError('priority', $data['priority'], PRIORITIES),
        'publishedAt' => dateError('published at', $data['publishedAt']),
        'expiresAt' => dateError('expires at', $data['expiresAt']),
        'content' => optionalText('content', $data['content'], 2000000),
        'status' => choiceError('status', $data['status'], CONTENT_STATUSES),
    ] + attachmentErrors($attachment);
    if (!$errors['expiresAt'] && !$errors['publishedAt'] && $data['expiresAt'] !== null
        && $data['publishedAt'] !== null && strtotime($data['expiresAt']) < strtotime($data['publishedAt'])) {
        $errors['expiresAt'] = 'The expires at field must be a date after or equal to published at.';
    }
    stopIfInvalid($errors);

    // New file data replaces the attachment; the same id keeps it; anything else removes it.
    $documentId = null;
    $newFile = null;
    db()->beginTransaction();
    try {
        if ($attachment && $attachment['data'] !== null) {
            [$documentId, $newFile] = storeDocument($attachment, (int) $user['user_id'], [], 'attachments');
        } elseif ($attachment && $existing
            && (int) $attachment['id'] === (int) $existing['attachment_document_id']) {
            $documentId = $existing['attachment_document_id'];
        }
        $values = [
            'title' => $data['title'],
            'author_name' => $user['full_name'],
            'category_id' => (int) $data['categoryId'],
            'content' => sanitizeRichText($data['content'] ?? '', true),
            'priority' => $data['priority'],
            // Valid through the end of the chosen day.
            'expires_at' => $data['expiresAt'] === null ? null
                : date('Y-m-d 23:59:59', strtotime($data['expiresAt'])),
            'status' => $data['status'],
            'published_at' => publishedAt($data['publishedAt'], $data['status']),
            'campus_id' => $data['campusId'],
            'attachment_document_id' => $documentId,
            'updated_at' => now(),
        ];
        if ($id === null) {
            $values += ['created_by' => $user['user_id'], 'created_at' => now()];
        }
        $savedId = saveRow('announcements', 'announcement_id', $values, $id);
        db()->commit();
    } catch (Throwable $e) {
        if ($newFile) {
            unlink($newFile);
        }
        throw $e;
    }
    respond(announcementJson(findAnnouncement($savedId)), $id === null ? 201 : 200);
}

function addAnnouncement(array $user): never { saveAnnouncement($user); }
function updateAnnouncement(array $user, int $id): never { saveAnnouncement($user, $id); }

function deleteAnnouncement(array $user, int $id): never
{
    findAnnouncement($id);
    limitAuthor($user, 'announcements', 'announcement_id', $id);
    query('DELETE FROM announcements WHERE announcement_id = ?', [$id]);
    respond(['deleted' => true]);
}
