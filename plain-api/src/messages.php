<?php
declare(strict_types=1);

// Plain PHP version of MessageController: the public contact form and the admin inbox.
// Contact messages have ids like "c-5"; feedback ids look like "f-5".

/** Like input() for one value: strings are trimmed and empty ones become null, as in Laravel. */
function clean(mixed $value): mixed
{
    if (!is_string($value)) {
        return $value;
    }
    $value = trim($value);
    return $value === '' ? null : $value;
}

/** Error for a text value, or null if it is fine. */
function textError(string $label, mixed $value, int $max, int $min = 0): ?string
{
    if ($value === null) {
        return "The $label field is required.";
    }
    if (!is_string($value)) {
        return "The $label field must be a string.";
    }
    if (mb_strlen($value) < $min) {
        return "The $label field must be at least $min characters.";
    }
    return mb_strlen($value) > $max ? "The $label field must not be greater than $max characters." : null;
}

function contactOptions(): never
{
    respond(['campuses' => query(
        "SELECT campus_id AS id, name FROM campuses WHERE status = 'active' ORDER BY name"
    )->fetchAll()]);
}

function submitContact(): never
{
    $data = [];
    foreach (['fullName', 'email', 'subject', 'campusId', 'type', 'rating', 'category', 'message', 'website'] as $name) {
        $data[$name] = clean(input()[$name] ?? null);
    }
    $isFeedback = $data['type'] === 'feedback';

    $errors = [
        'fullName' => textError('full name', $data['fullName'], 150, 2),
        'email'    => textError('email', $data['email'], 150),
        'subject'  => textError('subject', $data['subject'], 220, 3),
        'message'  => textError('message', $data['message'], 5000, 10),
    ];
    if (!$errors['email'] && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'The email field must be a valid email address.';
    }
    if ($data['campusId'] !== null && (filter_var($data['campusId'], FILTER_VALIDATE_INT) === false
        || !value('SELECT 1 FROM campuses WHERE campus_id = ?', [(int) $data['campusId']]))) {
        $errors['campusId'] = 'The selected campus id is invalid.';
    }
    if (!in_array($data['type'], ['inquiry', 'feedback'], true)) {
        $errors['type'] = $data['type'] === null ? 'The type field is required.' : 'The selected type is invalid.';
    }
    if ($data['rating'] === null) {
        $errors['rating'] = $isFeedback ? 'The rating field is required when type is feedback.' : null;
    } elseif (($rating = filter_var($data['rating'], FILTER_VALIDATE_INT)) === false || $rating < 1 || $rating > 5) {
        $errors['rating'] = 'The rating field must be between 1 and 5.';
    }
    if ($data['category'] !== null || $isFeedback) {
        $errors['category'] = $data['category'] === null
            ? 'The category field is required when type is feedback.'
            : textError('category', $data['category'], 50);
    }
    if ($data['website'] !== null) {
        $errors['website'] = textError('website', $data['website'], 255);
    }
    if ($errors = array_filter($errors)) {
        invalid($errors);
    }

    // "website" is a hidden field that only bots fill in: pretend it worked.
    if ($data['website'] !== null) {
        respond(['submitted' => true]);
    }

    // At most 5 submissions per address every 15 minutes.
    $key = 'contact:' . clientAddress($_SERVER, config()['trusted_proxies'] ?? []);
    if (throttle($key, 'read') >= 5) {
        fail(429, 'Too many submissions. Please wait before trying again.');
    }
    throttle($key, 'hit');

    $campusId = $data['campusId'] === null ? null : (int) $data['campusId'];
    $email = strtolower($data['email']);

    if ($isFeedback) {
        query(
            "INSERT INTO feedback_submissions (campus_id, full_name, email, message, category, rating, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'new', ?)",
            [$campusId, $data['fullName'], $email, $data['message'], $data['category'], (int) $data['rating'], now()]
        );
        $reference = 'FB-' . db()->lastInsertId();
    } else {
        query(
            "INSERT INTO contact_submissions (campus_id, full_name, email, message, subject, status, received_at)
             VALUES (?, ?, ?, ?, ?, 'unread', ?)",
            [$campusId, $data['fullName'], $email, $data['message'], $data['subject'], now()]
        );
        $reference = 'MSG-' . db()->lastInsertId();
    }

    respond(['submitted' => true, 'reference' => $reference], 201);
}

function isoDate(?string $value): string
{
    return $value ? str_replace(' ', 'T', $value) : '';
}

/** Contact messages, all of them or just one. */
function contactMessages(?int $id = null): array
{
    $rows = query(
        'SELECT c.submission_id, c.full_name, c.email, c.subject, c.message, c.status, c.reply_subject,
                c.reply_message, c.received_at, c.replied_at, ca.name AS campus_name, d.name AS department_name
         FROM contact_submissions c
         LEFT JOIN campuses ca ON ca.campus_id = c.campus_id
         LEFT JOIN departments d ON d.department_id = c.department_id'
        . ($id === null ? ' ORDER BY c.received_at DESC' : ' WHERE c.submission_id = ?'),
        $id === null ? [] : [$id]
    )->fetchAll();

    return array_map(fn (array $row) => [
        'id' => 'c-' . $row['submission_id'],
        'fullName' => $row['full_name'],
        'email' => $row['email'],
        'subject' => $row['subject'],
        'campusDepartment' => $row['campus_name'] ?: ($row['department_name'] ?? ''),
        'message' => $row['message'],
        'status' => $row['status'],
        'type' => 'inquiry',
        'rating' => null,
        'category' => '',
        'submittedAt' => isoDate($row['received_at']),
        'reply' => $row['reply_message'] ? [
            'subject' => $row['reply_subject'] ?: 'Re: ' . $row['subject'],
            'body' => $row['reply_message'],
            'sentAt' => isoDate($row['replied_at']),
        ] : null,
    ], $rows);
}

/** Feedback, all of it or just one. */
function feedbackMessages(?int $id = null): array
{
    $rows = query(
        'SELECT f.feedback_id, f.full_name, f.email, f.category, f.rating, f.message, f.status,
                f.created_at, ca.name AS campus_name
         FROM feedback_submissions f LEFT JOIN campuses ca ON ca.campus_id = f.campus_id'
        . ($id === null ? ' ORDER BY f.created_at DESC' : ' WHERE f.feedback_id = ?'),
        $id === null ? [] : [$id]
    )->fetchAll();

    return array_map(fn (array $row) => [
        'id' => 'f-' . $row['feedback_id'],
        'fullName' => $row['full_name'],
        'email' => $row['email'] ?? '',
        'subject' => $row['category'] . ' feedback',
        'campusDepartment' => $row['campus_name'] ?? '',
        'message' => $row['message'],
        'status' => in_array($row['status'], ['new', 'unread'], true) ? 'unread' : 'read',
        'type' => 'feedback',
        'rating' => (int) $row['rating'],
        'category' => $row['category'],
        'submittedAt' => isoDate($row['created_at']),
        'reply' => null,
    ], $rows);
}

function listMessages(array $user): never
{
    $all = [...contactMessages(), ...feedbackMessages()];
    usort($all, fn (array $a, array $b) => strcmp($b['submittedAt'], $a['submittedAt']));
    respond(['data' => $all]);
}

/** Split "c-5" into ['c', 5]. The router has already checked the format. */
function parseMessageId(string $id): array
{
    [$type, $key] = explode('-', $id, 2);
    return [$type, (int) $key];
}

function findMessage(string $type, int $key): array
{
    $found = $type === 'c' ? contactMessages($key) : feedbackMessages($key);
    return $found[0] ?? fail(404, $type === 'c' ? 'Message not found.' : 'Feedback not found.');
}

function showMessage(array $user, string $id): never
{
    respond(findMessage(...parseMessageId($id)));
}

function updateMessage(array $user, string $id): never
{
    [$type, $key] = parseMessageId($id);
    $input = input();
    $errors = [];
    $values = [];

    if (array_key_exists('status', $input)) {
        $status = clean($input['status']);
        if (!in_array($status, ['unread', 'read', 'responded'], true)) {
            $errors['status'] = 'The selected status is invalid.';
        }
        $values['status'] = $status;
    }

    $reply = is_array($input['reply'] ?? null) ? $input['reply'] : [];
    $hasReply = array_key_exists('subject', $reply) || array_key_exists('body', $reply);
    if ($hasReply) {
        $subject = clean($reply['subject'] ?? null);
        $body = clean($reply['body'] ?? null);
        $errors['reply.subject'] = textError('reply.subject', $subject, 220);
        $errors['reply.body'] = textError('reply.body', $body, 5000, 5);
    }
    if ($errors = array_filter($errors)) {
        invalid($errors);
    }
    if ($hasReply && $type === 'f') {
        fail(422, 'Feedback replies are not supported.');
    }
    findMessage($type, $key); // 404 if it does not exist

    if ($type === 'c') {
        if ($hasReply) {
            $values = ['status' => 'responded', 'reply_subject' => $subject,
                       'reply_message' => $body, 'replied_at' => now()];
        }
        if ($values) {
            $set = implode(', ', array_map(fn ($column) => "$column = ?", array_keys($values)));
            query("UPDATE contact_submissions SET $set WHERE submission_id = ?", [...array_values($values), $key]);
        }
    } elseif ($values) {
        query('UPDATE feedback_submissions SET status = ? WHERE feedback_id = ?',
            [$values['status'] === 'unread' ? 'new' : 'reviewed', $key]);
    }

    respond(findMessage($type, $key));
}

function deleteMessage(array $user, string $id): never
{
    [$type, $key] = parseMessageId($id);
    $sql = $type === 'c'
        ? 'DELETE FROM contact_submissions WHERE submission_id = ?'
        : 'DELETE FROM feedback_submissions WHERE feedback_id = ?';
    if (!query($sql, [$key])->rowCount()) {
        fail(404, 'Message not found.');
    }
    respond(['deleted' => true]);
}
