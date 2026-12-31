<?php
declare(strict_types=1);

// Step 9, part 4: events from CmsContentController.
// The read query and JSON shape are in content.php; shared checks are in news.php.

/** What the event is right now: published events become upcoming, ongoing or completed. */
function eventStatus(array $event): string
{
    if (in_array($event['state'], ['completed', 'cancelled', 'archived'], true)) {
        return $event['state'];
    }
    if ($event['state'] !== 'published') {
        return 'draft';
    }
    $start = $event['startDate'] . ' ' . ($event['startTime'] ?: '00:00') . ':00';
    $end = $event['endDate'] . ' ' . ($event['endTime'] ?: '23:59') . ':00';

    if (now() < $start) {
        return 'upcoming';
    }
    return now() > $end ? 'completed' : 'ongoing';
}

function listEvents(array $user): never
{
    $filters = filters([
        'q' => 'text',
        'category' => ['event_categories', 'category_id'],
        'status' => ['in' => ['draft', 'upcoming', 'ongoing', 'completed', 'cancelled', 'archived']],
        'date' => ['in' => ['7', '30', '90', 'year', 'past']],
    ]);
    $where = [];
    $params = [];
    if (!empty($filters['q'])) {
        likeAny(['e.title', 'e.description', 'e.venue', 'e.organizer', 'ec.name'], $filters['q'], $where, $params);
    }
    if (!empty($filters['category'])) {
        $where[] = 'e.category_id = ?';
        $params[] = (int) $filters['category'];
    }
    // Unlike news, the day ranges here look forward from today.
    $date = $filters['date'] ?? null;
    if ($date === 'past') {
        $where[] = 'e.start_at < ?';
        $params[] = now();
    } elseif ($date === 'year') {
        $where[] = 'YEAR(e.start_at) = ?';
        $params[] = (int) date('Y');
    } elseif ($date !== null) {
        $where[] = 'DATE(e.start_at) BETWEEN ? AND ?';
        array_push($params, date('Y-m-d'), date('Y-m-d', strtotime('+' . ((int) $date - 1) . ' days')));
    }

    $events = array_map('eventJson', eventRows($where, $params));
    // Status depends on the current time, so it is filtered after the query (as in Laravel).
    if (!empty($filters['status'])) {
        $events = array_values(array_filter($events, fn (array $e) => eventStatus($e) === $filters['status']));
    }
    respond($events);
}

function findEvent(int $id): array
{
    return eventRows(['e.event_id = ?'], [$id])[0] ?? fail(404, 'Event not found.');
}

function showEvent(array $user, int $id): never
{
    respond(eventJson(findEvent($id)));
}

function timeError(string $label, mixed $value): ?string
{
    if ($value === null || (is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $value))) {
        return null;
    }
    return "The $label field must match the format H:i.";
}

function saveEvent(array $user, ?int $id = null): never
{
    limitAuthor($user, 'events', 'event_id', $id, clean(input()['state'] ?? null));
    $existing = $id === null ? null
        : (query('SELECT cover_media_id, campus_id FROM events WHERE event_id = ?', [$id])->fetch()
            ?: fail(404, 'Event not found.'));
    $data = cleanInput('title', 'categoryId', 'description', 'venue', 'startDate', 'endDate', 'startTime',
        'endTime', 'organizer', 'state', 'banner');
    // venue and organizer limits match the database columns.
    $errors = [
        'title' => textError('title', $data['title'], 255),
        'categoryId' => requiredIdError('category id', $data['categoryId'], 'event_categories', 'category_id'),
        'description' => optionalText('description', $data['description'], 2000000),
        'venue' => optionalText('venue', $data['venue'], 200),
        'startDate' => $data['startDate'] === null
            ? 'The start date field is required.' : dateError('start date', $data['startDate']),
        'endDate' => dateError('end date', $data['endDate']),
        'startTime' => timeError('start time', $data['startTime']),
        'endTime' => timeError('end time', $data['endTime']),
        'organizer' => optionalText('organizer', $data['organizer'], 150),
        'state' => choiceError('state', $data['state'], ['draft', 'published']),
        'banner' => optionalText('banner', $data['banner'], 7500000),
    ];
    if (!$errors['startDate'] && !$errors['endDate'] && $data['endDate'] !== null
        && strtotime($data['endDate']) < strtotime($data['startDate'])) {
        $errors['endDate'] = 'The end date field must be a date after or equal to start date.';
    }
    // The description column holds 65,535 characters, counted after cleaning.
    $description = $errors['description'] ? '' : sanitizeRichText($data['description'] ?? '');
    if (mb_strlen($description) > 65535) {
        $errors['description'] = 'The description field must not be greater than 65535 characters.';
    }
    stopIfInvalid($errors);

    $startDate = date('Y-m-d', strtotime($data['startDate']));
    $endDate = date('Y-m-d', strtotime($data['endDate'] ?? $data['startDate']));
    $startAt = "$startDate " . ($data['startTime'] ?? '00:00') . ':00';
    $endAt = "$endDate " . ($data['endTime'] ?? '23:59') . ':00';
    if ($data['startTime'] && $data['endTime'] && $startDate === $endDate && $endAt <= $startAt) {
        fail(422, 'The end time must be after the start time.');
    }

    // A new data: image replaces the banner; an empty one removes it.
    $imageId = keptImage($existing['cover_media_id'] ?? null, 'banner', $data['banner']);
    $newFile = null;
    db()->beginTransaction();
    try {
        if (str_starts_with((string) $data['banner'], 'data:')) {
            [$imageId, $newFile] = storeImage($data['banner'], (int) $user['user_id']);
        }
        $values = [
            'title' => $data['title'],
            // The form has no campus field: keep the event's campus; new events get the first one.
            'campus_id' => $existing['campus_id']
                ?? (value('SELECT campus_id FROM campuses ORDER BY campus_id LIMIT 1') ?: null),
            'description' => $description,
            'category_id' => (int) $data['categoryId'],
            'venue' => $data['venue'],
            'start_at' => $startAt,
            'end_at' => $endAt,
            'organizer' => $data['organizer'],
            'status' => $data['state'],
            'cover_media_id' => $imageId,
            'updated_at' => now(),
        ];
        if ($id === null) {
            $values += ['created_by' => $user['user_id'],
                        'slug' => uniqueSlug('events', $data['title'], 0, 'event_id', 243), 'created_at' => now()];
        }
        $savedId = saveRow('events', 'event_id', $values, $id);
        db()->commit();
    } catch (Throwable $e) {
        if ($newFile) {
            unlink($newFile);
        }
        throw $e;
    }
    respond(eventJson(findEvent($savedId)), $id === null ? 201 : 200);
}

function addEvent(array $user): never { saveEvent($user); }
function updateEvent(array $user, int $id): never { saveEvent($user, $id); }

function deleteEvent(array $user, int $id): never
{
    findEvent($id);
    limitAuthor($user, 'events', 'event_id', $id);
    query('DELETE FROM events WHERE event_id = ?', [$id]);
    respond(['deleted' => true]);
}
