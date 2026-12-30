<?php
// Contact form (public) and Messages (admin). Uses login_attempts() from auth.php as a rate limit

if (!preg_match('#^/api/(contact/options|contact-submissions|messages(?:/([cf])-(\d+))?)$#', $path, $m)) {
    return;
}
$input = json_decode(file_get_contents('php://input'), true) ?: [];
$text = fn(string $k): string => trim((string) ($input[$k] ?? ''));

// ---------- Public contact form ----------
if ($m[1] === 'contact/options' && $method === 'GET') {
    send_json(['campuses' => $pdo->query("SELECT campus_id AS id, name FROM campuses WHERE status = 'active' ORDER BY name")->fetchAll()]);
}

if ($m[1] === 'contact-submissions' && $method === 'POST') {
    check_csrf_header();
    $name = $text('fullName');
    $email = strtolower($text('email'));
    $subject = $text('subject');
    $message = $text('message');
    $type = $text('type');
    $category = $text('category');
    $rating = (int) $text('rating');
    $campusId = (int) $text('campusId') ?: null;

    if (mb_strlen($name) < 2 || mb_strlen($name) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 150
        || mb_strlen($subject) < 3 || mb_strlen($subject) > 220 || mb_strlen($message) < 10 || mb_strlen($message) > 5000
        || !in_array($type, ['inquiry', 'feedback'], true)) {
        send_json(['message' => 'Check your name, email, subject (3+) and message (10+ characters).'], 422);
    }
    if ($type === 'feedback' && ($rating < 1 || $rating > 5 || $category === '' || mb_strlen($category) > 50)) {
        send_json(['message' => 'Feedback needs a category and a rating from 1 to 5.'], 422);
    }
    if ($campusId) {
        $stmt = $pdo->prepare('SELECT 1 FROM campuses WHERE campus_id = ?');
        $stmt->execute([$campusId]);
        if (!$stmt->fetch()) {
            send_json(['message' => 'Select a valid campus.'], 422);
        }
    }
    // hidden "website" field is only filled by bots
    if ($text('website') !== '') {
        send_json(['submitted' => true]);
    }
    $key = 'contact|' . ($_SERVER['REMOTE_ADDR'] ?? '');
    if (login_attempts($key) >= 5) {
        send_json(['message' => 'Too many submissions. Please wait before trying again.'], 429);
    }
    login_attempts($key, 'hit');

    if ($type === 'feedback') {
        $pdo->prepare("INSERT INTO feedback_submissions (campus_id, full_name, email, message, category, rating, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, 'new', NOW())")->execute([$campusId, $name, $email, $message, $category, $rating]);
        $reference = 'FB-' . $pdo->lastInsertId();
    } else {
        $pdo->prepare("INSERT INTO contact_submissions (campus_id, full_name, email, message, subject, status, received_at)
            VALUES (?, ?, ?, ?, ?, 'unread', NOW())")->execute([$campusId, $name, $email, $message, $subject]);
        $reference = 'MSG-' . $pdo->lastInsertId();
    }
    send_json(['submitted' => true, 'reference' => $reference], 201);
}

if (strpos($m[1], 'messages') !== 0) {
    send_json(['message' => 'Not found.'], 404);
}

// ---------- Admin messages ----------
$user = require_user($pdo);
if (!in_array($user['role'], ['admin', 'editor', 'author'], true)) {
    send_json(['message' => 'You do not have permission for this action.'], 403);
}
if ($method !== 'GET') {
    check_csrf_header();
}
$iso = fn(?string $date): string => $date ? str_replace(' ', 'T', $date) : '';

$contactSql = 'SELECT c.*, ca.name AS campus_name, d.name AS department_name FROM contact_submissions c
    LEFT JOIN campuses ca ON ca.campus_id = c.campus_id
    LEFT JOIN departments d ON d.department_id = c.department_id';
$feedbackSql = 'SELECT f.*, ca.name AS campus_name FROM feedback_submissions f
    LEFT JOIN campuses ca ON ca.campus_id = f.campus_id';

$contactJson = fn(array $r): array => [
    'id' => 'c-' . $r['submission_id'],
    'fullName' => $r['full_name'],
    'email' => $r['email'],
    'subject' => $r['subject'],
    'campusDepartment' => $r['campus_name'] ?: ($r['department_name'] ?? ''),
    'message' => $r['message'],
    'status' => $r['status'],
    'type' => 'inquiry',
    'rating' => null,
    'category' => '',
    'submittedAt' => $iso($r['received_at']),
    'reply' => $r['reply_message'] ? [
        'subject' => $r['reply_subject'] ?: 'Re: ' . $r['subject'],
        'body' => $r['reply_message'],
        'sentAt' => $iso($r['replied_at']),
    ] : null,
];
$feedbackJson = fn(array $r): array => [
    'id' => 'f-' . $r['feedback_id'],
    'fullName' => $r['full_name'],
    'email' => $r['email'] ?? '',
    'subject' => $r['category'] . ' feedback',
    'campusDepartment' => $r['campus_name'] ?? '',
    'message' => $r['message'],
    'status' => in_array($r['status'], ['new', 'unread'], true) ? 'unread' : 'read',
    'type' => 'feedback',
    'rating' => (int) $r['rating'],
    'category' => $r['category'],
    'submittedAt' => $iso($r['created_at']),
    'reply' => null,
];

$kind = $m[2] ?? '';
$id = (int) ($m[3] ?? 0);

if ($kind === '') {
    if ($method !== 'GET') {
        send_json(['message' => 'Not found.'], 404);
    }
    $all = array_merge(
        array_map($contactJson, $pdo->query($contactSql)->fetchAll()),
        array_map($feedbackJson, $pdo->query($feedbackSql)->fetchAll())
    );
    usort($all, fn($a, $b) => strcmp($b['submittedAt'], $a['submittedAt']));
    send_json(['data' => $all]);
}

$isContact = $kind === 'c';
$table = $isContact ? 'contact_submissions' : 'feedback_submissions';
$key = $isContact ? 'submission_id' : 'feedback_id';

$find = function () use ($pdo, $isContact, $contactSql, $feedbackSql, $contactJson, $feedbackJson, $id): array {
    $stmt = $pdo->prepare($isContact ? "$contactSql WHERE c.submission_id = ?" : "$feedbackSql WHERE f.feedback_id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        send_json(['message' => 'Message not found.'], 404);
    }
    return $isContact ? $contactJson($row) : $feedbackJson($row);
};
$find();

if ($method === 'GET') {
    send_json($find());
}

if ($method === 'PUT') {
    $status = (string) ($input['status'] ?? '');
    if ($status !== '' && !in_array($status, ['unread', 'read', 'responded'], true)) {
        send_json(['message' => 'Invalid status.'], 422);
    }
    $reply = $input['reply'] ?? null;
    if ($reply !== null) {
        if (!$isContact) {
            send_json(['message' => 'Feedback replies are not supported.'], 422);
        }
        $subject = trim((string) ($reply['subject'] ?? ''));
        $body = trim((string) ($reply['body'] ?? ''));
        if ($subject === '' || mb_strlen($subject) > 220 || mb_strlen($body) < 5 || mb_strlen($body) > 5000) {
            send_json(['message' => 'Enter a reply subject and a message of 5+ characters.'], 422);
        }
        $pdo->prepare("UPDATE contact_submissions SET status = 'responded', reply_subject = ?, reply_message = ?,
            replied_at = NOW() WHERE submission_id = ?")->execute([$subject, $body, $id]);
    } elseif ($status !== '') {
        if (!$isContact) {
            $status = $status === 'unread' ? 'new' : 'reviewed';
        }
        $pdo->prepare("UPDATE $table SET status = ? WHERE $key = ?")->execute([$status, $id]);
    }
    send_json($find());
}

if ($method === 'DELETE') {
    $pdo->prepare("DELETE FROM $table WHERE $key = ?")->execute([$id]);
    send_json(['deleted' => true]);
}
