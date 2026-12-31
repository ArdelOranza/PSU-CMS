<?php
// Who may see and change what. Included first by index.php

// News "n" the public may see: published, and its date has arrived
function public_news_sql(): string
{
    $today = date('Y-m-d');
    return "n.status = 'published' AND (n.published_at IS NULL OR DATE(n.published_at) <= '$today')";
}

// Media "m" is public only while something the public can see uses it
function public_media_sql(): string
{
    $today = date('Y-m-d');
    return "(EXISTS (SELECT 1 FROM news n WHERE n.cover_media_id = m.media_id AND " . public_news_sql() . ")
        OR EXISTS (SELECT 1 FROM events e WHERE e.cover_media_id = m.media_id AND e.status = 'published')
        OR EXISTS (SELECT 1 FROM faculty_staff f WHERE f.photo_media_id = m.media_id AND f.status = 'active')
        OR EXISTS (SELECT 1 FROM colleges c WHERE (c.logo_media_id = m.media_id OR c.header_media_id = m.media_id)
                   AND c.status = 'active')
        OR EXISTS (SELECT 1 FROM homepage_section_items i JOIN homepage_sections s ON s.section_id = i.section_id
                   WHERE i.media_id = m.media_id AND s.is_visible = 1 AND s.campus_id IS NULL)
        OR EXISTS (SELECT 1 FROM site_settings t WHERE t.setting_key = 'logo_media_id'
                   AND t.setting_value = m.media_id))";
}

function is_public_media(int $id): bool
{
    global $pdo;
    $stmt = $pdo->prepare('SELECT 1 FROM media m WHERE m.media_id = ? AND ' . public_media_sql());
    $stmt->execute([$id]);
    return (bool) $stmt->fetchColumn();
}

// Public address if the image is public, otherwise the signed-in one (for CMS previews)
function image_url($id): string
{
    if (!$id) {
        return '';
    }
    return 'http://' . $_SERVER['HTTP_HOST'] . (is_public_media((int) $id) ? '/api/public/media/' : '/api/media/') . $id;
}

// An attachment follows its announcement, news or page. Other documents follow their access level.
// Returns SQL conditions on documents "d": [may be listed publicly, may be downloaded publicly]
function public_document_sql(): array
{
    $today = date('Y-m-d');
    $current = "a.status = 'published' AND (a.published_at IS NULL OR DATE(a.published_at) <= '$today')
        AND (a.expires_at IS NULL OR DATE(a.expires_at) >= '$today')";
    $attached = '(EXISTS (SELECT 1 FROM announcements a WHERE a.attachment_document_id = d.document_id)
        OR EXISTS (SELECT 1 FROM content_attachments ca WHERE ca.document_id = d.document_id))';
    $live = "(EXISTS (SELECT 1 FROM announcements a WHERE a.attachment_document_id = d.document_id AND $current)
        OR EXISTS (SELECT 1 FROM content_attachments ca JOIN announcements a ON a.announcement_id = ca.announcement_id
                   WHERE ca.document_id = d.document_id AND $current)
        OR EXISTS (SELECT 1 FROM content_attachments ca JOIN news n ON n.news_id = ca.news_id
                   WHERE ca.document_id = d.document_id AND " . public_news_sql() . ")
        OR EXISTS (SELECT 1 FROM content_attachments ca JOIN pages p ON p.page_id = ca.page_id
                   WHERE ca.document_id = d.document_id AND p.status = 'published'))";
    // a removed attachment is not named publicly
    $listed = "(NOT $attached OR $live) AND NOT (COALESCE(d.file_path, '') LIKE 'private/attachments/%'
        AND d.access_level = 'private' AND NOT $attached)";
    return [$listed, "($live OR (d.access_level = 'public' AND NOT $attached))"];
}

function forbid(string $message = 'You do not have permission for this action.'): void
{
    send_json(['message' => $message], 403);
}

// For areas authors may read but not change
function block_author_write(array $user): void
{
    if ($user['role'] === 'author' && $_SERVER['REQUEST_METHOD'] !== 'GET') {
        forbid();
    }
}

// Authors change only their own records and, where there is a status, only drafts
function limit_author(array $user, string $table, string $key, ?int $id, ?string $statusField = null,
    string $owner = 'created_by'): void
{
    global $pdo;
    if ($user['role'] !== 'author') {
        return;
    }
    if ($statusField && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        if (trim((string) ($in[$statusField] ?? '')) !== 'draft') {
            forbid('Authors can only save drafts. Ask an editor to publish.');
        }
    }
    if (!$id) {
        return;
    }
    $stmt = $pdo->prepare("SELECT * FROM $table WHERE $key = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Record not found.'], 404);
    }
    if ((int) $row[$owner] !== $user['id']) {
        forbid('Authors can only change their own work.');
    }
    if (isset($row['status']) && $row['status'] !== 'draft') {
        forbid('Authors can only change drafts. Ask an editor to make this change.');
    }
}
