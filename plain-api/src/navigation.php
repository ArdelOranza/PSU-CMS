<?php
declare(strict_types=1);

// Manageable navigation bar (navigation_items). One level of dropdowns.

const NAV_SELECT = 'SELECT nav_id AS id, parent_id AS parentId, location, label, url,
    display_order AS displayOrder FROM navigation_items';

/** Menu of one location as a tree, in display order. */
function navigationTree(string $location): array
{
    $rows = query(NAV_SELECT . ' WHERE location = ? ORDER BY display_order, nav_id', [$location])->fetchAll();
    $tree = [];
    foreach ($rows as $row) {
        if ($row['parentId'] === null) {
            $tree[$row['id']] = $row + ['children' => []];
        }
    }
    foreach ($rows as $row) {
        if ($row['parentId'] !== null && isset($tree[$row['parentId']])) {
            $tree[$row['parentId']]['children'][] = $row;
        }
    }
    return array_values($tree);
}

function navLocation(): string
{
    return filters(['location' => 'text'])['location'] ?? 'header';
}

function publicNavigation(): never
{
    respond(navigationTree(navLocation()));
}

function listNavigation(array $user): never
{
    respond(navigationTree(navLocation()));
}

function findNavItem(int $id): array
{
    return query(NAV_SELECT . ' WHERE nav_id = ?', [$id])->fetch() ?: fail(404, 'Menu item not found.');
}

/** http(s) addresses and paths inside the site only. */
function safeLink(string $url): bool
{
    return preg_match('#^https?://[^\s<>"\']+$#iD', $url) === 1
        || preg_match('#^(?![/\\\\]{2})[^\s<>"\':\\\\]*$#D', $url) === 1;
}

function saveNavItem(array $user, ?int $id = null): never
{
    $existing = $id === null ? null : findNavItem($id);
    $data = cleanInput('label', 'url', 'location', 'parentId');
    $location = $data['location'] ?? $existing['location'] ?? 'header';
    $parentId = array_key_exists('parentId', input()) ? $data['parentId'] : ($existing['parentId'] ?? null);

    $errors = [
        'label' => textError('label', $data['label'], 100),
        'url' => optionalText('url', $data['url'], 500),
        'location' => textError('location', $location, 50),
    ];
    if (!$errors['url'] && $data['url'] !== null && !safeLink($data['url'])) {
        $errors['url'] = 'Use a web address or a path inside the site.';
    }
    if ($parentId !== null) {
        $parent = filter_var($parentId, FILTER_VALIDATE_INT) === false ? false
            : query(NAV_SELECT . ' WHERE nav_id = ?', [(int) $parentId])->fetch();
        if (!$parent || $parent['parentId'] !== null || (int) $parent['id'] === $id
            || $parent['location'] !== $location) {
            $errors['parentId'] = 'Choose a top-level item in the same menu.';
        }
    }
    $hasChildren = $id !== null && value('SELECT 1 FROM navigation_items WHERE parent_id = ?', [$id]);
    if ($hasChildren && ($parentId !== null || $location !== $existing['location'])) {
        $errors['parentId'] = 'Move or delete the items under this one first.';
    }
    stopIfInvalid($errors);

    $values = [
        'label' => $data['label'],
        'url' => $data['url'],
        'location' => $location,
        'parent_id' => $parentId === null ? null : (int) $parentId,
        'updated_by' => $user['user_id'],
        'updated_at' => now(),
    ];
    if ($id === null) {
        $values['display_order'] = 1 + (int) value(
            'SELECT COALESCE(MAX(display_order), 0) FROM navigation_items WHERE location = ?', [$location]);
    }
    respond(findNavItem(saveRow('navigation_items', 'nav_id', $values, $id)), $id === null ? 201 : 200);
}

function addNavItem(array $user): never { saveNavItem($user); }
function updateNavItem(array $user, int $id): never { saveNavItem($user, $id); }

/** Items under a deleted dropdown are deleted with it (database rule). */
function deleteNavItem(array $user, int $id): never
{
    findNavItem($id);
    query('DELETE FROM navigation_items WHERE nav_id = ?', [$id]);
    respond(['deleted' => true]);
}

/** Give rows the order of the ids sent, as {"ids": [3, 1, 2]}. */
function saveOrder(string $table, string $idColumn): void
{
    $ids = input()['ids'] ?? null;
    if (!is_array($ids) || !$ids || count($ids) > 200
        || array_filter($ids, fn ($i) => !is_int($i) || !rowExists($table, $idColumn, $i))
        || count(array_unique($ids)) !== count($ids)) {
        invalid(['ids' => 'Send the list of existing ids in the new order.']);
    }
    db()->beginTransaction();
    foreach (array_values($ids) as $position => $id) {
        query("UPDATE $table SET display_order = ? WHERE $idColumn = ?", [$position + 1, $id]);
    }
    db()->commit();
}

function orderNavigation(array $user): never
{
    saveOrder('navigation_items', 'nav_id');
    respond(['saved' => true]);
}
