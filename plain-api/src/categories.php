<?php
declare(strict_types=1);

// Step 9, part 1: the four category types from CmsContentController,
// plus /api/options and /api/health. Function names ending in "Category(ies)".

/**
 * Validated name and description for a category. Lengths match the database
 * columns, so a long value gives a clear error instead of a server error.
 */
function categoryFields(string $table, int $nameMax, int $descriptionMax, int $ignoreId = 0): array
{
    $name = clean(input()['name'] ?? null);
    $description = clean(input()['description'] ?? null);
    $errors = [
        'name' => textError('name', $name, $nameMax),
        'description' => optionalText('description', $description, $descriptionMax),
    ];
    if (!$errors['name'] && value("SELECT 1 FROM $table WHERE name = ? AND category_id <> ?", [$name, $ignoreId])) {
        $errors['name'] = 'The name has already been taken.';
    }
    if ($errors = array_filter($errors)) {
        invalid($errors);
    }
    return [$name, $description];
}

function requireCategory(string $table, int $id): void
{
    if (!value("SELECT 1 FROM $table WHERE category_id = ?", [$id])) {
        fail(404, 'Category not found.');
    }
}

// News and announcement categories work the same way.

/** kind => [category table, table that links content to a category] */
const CONTENT_CATEGORIES = [
    'news' => ['news_categories', 'news_category_map'],
    'announcement' => ['announcement_categories', 'announcements'],
];

function contentCategorySelect(string $kind): string
{
    [$table, $map] = CONTENT_CATEGORIES[$kind];
    return "SELECT c.category_id AS id, c.name, c.slug, c.description,
                   (SELECT COUNT(*) FROM $map m WHERE m.category_id = c.category_id) AS contentCount
            FROM $table c";
}

function listContentCategories(string $kind): never
{
    $filters = filters(['q' => 'text']);
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny(['c.name', 'c.description'], $filters['q'], $where, $params);
    }
    respond(pageRows(contentCategorySelect($kind) . whereSql($where) . ' ORDER BY c.name, c.category_id', $params));
}

/** Lower-case words joined by dashes; may be empty. */
function slugify(string $text): string
{
    $ascii = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) : $text;
    $slug = str_replace(['_', '@'], ['-', '-at-'], strtolower($ascii));
    $slug = (string) preg_replace('/[^-a-z0-9\s]+/', '', $slug);
    $slug = trim((string) preg_replace('/[-\s]+/', '-', $slug), '-');
    return $slug;
}

/** Web-address form of a name, unique within the table. */
function uniqueSlug(string $table, string $name, int $ignoreId = 0, string $idColumn = 'category_id', int $max = 140): string
{
    $slug = slugify($name);
    $slug = substr($slug !== '' ? $slug : bin2hex(random_bytes(5)), 0, $max);

    $candidate = $slug;
    for ($suffix = 2; value("SELECT 1 FROM $table WHERE slug = ? AND $idColumn <> ?", [$candidate, $ignoreId]); $suffix++) {
        $candidate = "$slug-$suffix";
    }
    return $candidate;
}

function saveContentCategory(string $kind, ?int $id = null): never
{
    [$table] = CONTENT_CATEGORIES[$kind];
    $existing = null;
    if ($id !== null) {
        requireCategory($table, $id);
        $existing = query("SELECT name FROM $table WHERE category_id = ?", [$id])->fetch();
    }
    [$name, $description] = categoryFields($table, 80, 5000, $id ?? 0);

    if ($id === null) {
        query("INSERT INTO $table (name, slug, description) VALUES (?, ?, ?)",
            [$name, uniqueSlug($table, $name), $description]);
        $categoryId = (int) db()->lastInsertId();
    } else {
        query("UPDATE $table SET name = ?, description = ? WHERE category_id = ?", [$name, $description, $id]);
        if ($existing['name'] !== $name) {
            query("UPDATE $table SET slug = ? WHERE category_id = ?", [uniqueSlug($table, $name, $id), $id]);
        }
        $categoryId = $id;
    }

    respond(query(contentCategorySelect($kind) . ' WHERE c.category_id = ?', [$categoryId])->fetch(),
        $id === null ? 201 : 200);
}

function deleteContentCategory(string $kind, int $id): never
{
    [$table, $map] = CONTENT_CATEGORIES[$kind];
    requireCategory($table, $id);
    $count = (int) value("SELECT COUNT(*) FROM $map WHERE category_id = ?", [$id]);
    if ($count) {
        respond(['message' => 'Move the linked content to another category before deleting this category.',
                 'contentCount' => $count], 409);
    }
    query("DELETE FROM $table WHERE category_id = ?", [$id]);
    respond(['deleted' => true]);
}

function newsCategories(array $user): never { listContentCategories('news'); }
function addNewsCategory(array $user): never { saveContentCategory('news'); }
function updateNewsCategory(array $user, int $id): never { saveContentCategory('news', $id); }
function deleteNewsCategory(array $user, int $id): never { deleteContentCategory('news', $id); }
function announcementCategories(array $user): never { listContentCategories('announcement'); }
function addAnnouncementCategory(array $user): never { saveContentCategory('announcement'); }
function updateAnnouncementCategory(array $user, int $id): never { saveContentCategory('announcement', $id); }
function deleteAnnouncementCategory(array $user, int $id): never { deleteContentCategory('announcement', $id); }

// Event categories.

const EVENT_CATEGORY_SELECT = 'SELECT category_id AS id, name, description FROM event_categories';

function eventCategories(array $user): never
{
    $filters = filters(['q' => 'text']);
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny(['name', 'description'], $filters['q'], $where, $params);
    }
    respond(query(EVENT_CATEGORY_SELECT . whereSql($where) . ' ORDER BY name', $params)->fetchAll());
}

function saveEventCategory(?int $id = null): never
{
    if ($id !== null) {
        requireCategory('event_categories', $id);
    }
    [$name, $description] = categoryFields('event_categories', 80, 255, $id ?? 0);

    if ($id === null) {
        query('INSERT INTO event_categories (name, description) VALUES (?, ?)', [$name, $description]);
        $categoryId = (int) db()->lastInsertId();
        // The table has a second "id" column that mirrors category_id.
        query('UPDATE event_categories SET id = ? WHERE category_id = ?', [$categoryId, $categoryId]);
    } else {
        query('UPDATE event_categories SET name = ?, description = ? WHERE category_id = ?', [$name, $description, $id]);
        $categoryId = $id;
    }

    respond(query(EVENT_CATEGORY_SELECT . ' WHERE category_id = ?', [$categoryId])->fetch(), $id === null ? 201 : 200);
}

function addEventCategory(array $user): never { saveEventCategory(); }
function updateEventCategory(array $user, int $id): never { saveEventCategory($id); }

function deleteEventCategory(array $user, int $id): never
{
    requireCategory('event_categories', $id);
    if (value('SELECT 1 FROM events WHERE category_id = ? LIMIT 1', [$id])) {
        fail(409, 'Move or delete events that use this category first.');
    }
    query('DELETE FROM event_categories WHERE category_id = ?', [$id]);
    respond(['deleted' => true]);
}

// Document categories.

function documentCategorySelect(string $where = ''): string
{
    return "SELECT c.category_id AS id, c.name, c.description, COUNT(d.document_id) AS documentCount
            FROM document_categories c LEFT JOIN documents d ON d.category_id = c.category_id
            $where GROUP BY c.category_id, c.name, c.description ORDER BY c.name";
}

function documentCategories(array $user): never
{
    respond(query(documentCategorySelect())->fetchAll());
}

function saveDocumentCategory(?int $id = null): never
{
    if ($id !== null) {
        requireCategory('document_categories', $id);
    }
    [$name, $description] = categoryFields('document_categories', 80, 255, $id ?? 0);

    if ($id === null) {
        query('INSERT INTO document_categories (name, description) VALUES (?, ?)', [$name, $description]);
        $categoryId = (int) db()->lastInsertId();
    } else {
        query('UPDATE document_categories SET name = ?, description = ? WHERE category_id = ?', [$name, $description, $id]);
        $categoryId = $id;
    }

    respond(query(documentCategorySelect('WHERE c.category_id = ?'), [$categoryId])->fetch(), $id === null ? 201 : 200);
}

function addDocumentCategory(array $user): never { saveDocumentCategory(); }
function updateDocumentCategory(array $user, int $id): never { saveDocumentCategory($id); }

function deleteDocumentCategory(array $user, int $id): never
{
    requireCategory('document_categories', $id);
    $count = (int) value('SELECT COUNT(*) FROM documents WHERE category_id = ?', [$id]);
    if ($count) {
        respond(['message' => 'Move or delete the documents in this category before deleting it.',
                 'documentCount' => $count], 409);
    }
    query('DELETE FROM document_categories WHERE category_id = ?', [$id]);
    respond(['deleted' => true]);
}

// Lists used by the CMS forms.

function cmsHealth(array $user): never
{
    respond(['status' => 'ok', 'database' => value('SELECT DATABASE()')]);
}

function cmsOptions(array $user): never
{
    $rows = fn (string $sql) => query($sql)->fetchAll();
    $column = fn (string $sql) => query($sql)->fetchAll(PDO::FETCH_COLUMN);

    respond([
        'newsCategories'         => $rows('SELECT category_id AS id, name FROM news_categories ORDER BY name'),
        'announcementCategories' => $rows('SELECT category_id AS id, name FROM announcement_categories ORDER BY name'),
        'eventCategories'        => $rows(EVENT_CATEGORY_SELECT . ' ORDER BY name'),
        'campuses'               => $rows('SELECT campus_id AS id, name, status FROM campuses ORDER BY name'),
        'colleges'               => $rows('SELECT college_id AS id, campus_id AS campusId, name, code, status
                                           FROM colleges ORDER BY name'),
        'departments'            => $rows('SELECT department_id AS id, college_id AS collegeId, campus_id AS campusId,
                                           name, status FROM departments ORDER BY name'),
        'documentCategories'     => $rows('SELECT category_id AS id, name, description FROM document_categories ORDER BY name'),
        'degreeLevels'           => $column('SELECT DISTINCT degree_level FROM programs ORDER BY degree_level'),
        'userRoles'              => $column('SELECT DISTINCT role FROM users ORDER BY role'),
    ]);
}
