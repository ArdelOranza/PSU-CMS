<?php
declare(strict_types=1);

// Homepage sections: add, edit, copy, delete and reorder.
// There is no database column for a section's layout, so layout is not saved yet.

const SECTION_SELECT = 'SELECT section_id AS id, section_key AS `key`, title, display_order AS displayOrder,
    is_visible AS isVisible FROM homepage_sections';

function sectionJson(array $row): array
{
    $items = query(
        'SELECT item_id AS id, media_id AS mediaId, title, subtitle, url, display_order AS displayOrder
         FROM homepage_section_items WHERE section_id = ? ORDER BY display_order, item_id',
        [$row['id']]
    )->fetchAll();
    $row['isVisible'] = (bool) $row['isVisible'];
    $row['items'] = array_map(fn (array $i) => $i + ['imageUrl' => imageUrl($i['mediaId'])], $items);
    return $row;
}

function sectionList(string $where = ''): array
{
    return array_map('sectionJson',
        query(SECTION_SELECT . " $where ORDER BY display_order, section_id")->fetchAll());
}

function publicSections(): never
{
    respond(sectionList('WHERE is_visible = 1 AND campus_id IS NULL'));
}

function listSections(array $user): never
{
    respond(sectionList('WHERE campus_id IS NULL'));
}

function findSection(int $id): array
{
    return query(SECTION_SELECT . ' WHERE section_id = ?', [$id])->fetch() ?: fail(404, 'Section not found.');
}

function showSection(array $user, int $id): never
{
    respond(sectionJson(findSection($id)));
}

/** A key that no other section uses. */
function sectionKey(string $text): string
{
    $base = substr(slugify($text) ?: 'section', 0, 45);
    $key = $base;
    for ($n = 2; value('SELECT 1 FROM homepage_sections WHERE section_key = ?', [$key]); $n++) {
        $key = "$base-$n";
    }
    return $key;
}

function nextSectionOrder(): int
{
    return 1 + (int) value('SELECT COALESCE(MAX(display_order), 0) FROM homepage_sections');
}

/** Validated items, or null when the request did not send any. */
function sectionItems(array &$errors): ?array
{
    if (!array_key_exists('items', input())) {
        return null;
    }
    $sent = input()['items'];
    if (!is_array($sent) || count($sent) > 50) {
        $errors['items'] = 'Send up to 50 items.';
        return null;
    }
    $items = [];
    foreach (array_values($sent) as $n => $item) {
        $item = is_array($item) ? $item : [];
        $title = clean($item['title'] ?? null);
        $subtitle = clean($item['subtitle'] ?? null);
        $url = clean($item['url'] ?? null);
        $mediaId = clean($item['mediaId'] ?? null);
        $error = optionalText('item title', $title, 200)
            ?? optionalText('item subtitle', $subtitle, 255)
            ?? optionalText('item url', $url, 500)
            ?? optionalIdError('media id', $mediaId, 'media', 'media_id');
        if (!$error && $url !== null && !safeLink($url)) {
            $error = 'Use a web address or a path inside the site.';
        }
        if ($error) {
            $errors["items.$n"] = $error;
        }
        $items[] = [$mediaId, $title, $subtitle, $url];
    }
    return $items;
}

function saveSection(array $user, ?int $id = null): never
{
    $existing = $id === null ? null : findSection($id);
    $data = cleanInput('title');
    $errors = ['title' => textError('title', $data['title'], 150)];
    $visible = input()['isVisible'] ?? ($existing['isVisible'] ?? true);
    if (!in_array($visible, [true, false, 0, 1], true)) {
        $errors['isVisible'] = 'The visible field must be true or false.';
    }
    $items = sectionItems($errors);
    stopIfInvalid($errors);

    $values = [
        'title' => $data['title'],
        'is_visible' => (int) $visible,
        'updated_by' => $user['user_id'],
        'updated_at' => now(),
    ];
    db()->beginTransaction();
    if ($id === null) {
        $values += ['section_key' => sectionKey($data['title']), 'display_order' => nextSectionOrder()];
    }
    $savedId = saveRow('homepage_sections', 'section_id', $values, $id);
    if ($items !== null) {
        query('DELETE FROM homepage_section_items WHERE section_id = ?', [$savedId]);
        foreach ($items as $n => $item) {
            query('INSERT INTO homepage_section_items (section_id, media_id, title, subtitle, url, display_order)
                   VALUES (?, ?, ?, ?, ?, ?)', [$savedId, ...$item, $n + 1]);
        }
    }
    db()->commit();
    respond(sectionJson(findSection($savedId)), $id === null ? 201 : 200);
}

function addSection(array $user): never { saveSection($user); }
function updateSection(array $user, int $id): never { saveSection($user, $id); }

/** The copy starts hidden so it can be edited before anyone sees it. */
function copySection(array $user, int $id): never
{
    $source = findSection($id);
    db()->beginTransaction();
    $copyId = saveRow('homepage_sections', 'section_id', [
        'title' => mb_substr((string) $source['title'], 0, 143) . ' (copy)',
        'section_key' => sectionKey($source['key'] . ' copy'),
        'display_order' => nextSectionOrder(),
        'is_visible' => 0,
        'updated_by' => $user['user_id'],
        'updated_at' => now(),
    ], null);
    query('INSERT INTO homepage_section_items (section_id, media_id, title, subtitle, url, display_order)
           SELECT ?, media_id, title, subtitle, url, display_order FROM homepage_section_items
           WHERE section_id = ?', [$copyId, $id]);
    db()->commit();
    respond(sectionJson(findSection($copyId)), 201);
}

function deleteSection(array $user, int $id): never
{
    findSection($id);
    query('DELETE FROM homepage_sections WHERE section_id = ?', [$id]);
    respond(['deleted' => true]);
}

function orderSections(array $user): never
{
    saveOrder('homepage_sections', 'section_id');
    respond(['saved' => true]);
}
