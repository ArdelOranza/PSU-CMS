<?php
// Homepage: text settings, banners and featured content. Uses clean_html() from events.php

if (!preg_match('#^/api/homepage(?:/(public|settings|banners|featured|content/(news|announcements|events))(?:/(\d+))?(/image)?)?$#', $path, $m)) {
    return;
}
$part = $m[1] ?? '';
$id = (int) ($m[3] ?? 0);
$isImage = !empty($m[4]);
$storage = __DIR__ . '/../laravel-admin-api/storage/app/public/';

// ---------- Banner image (public) ----------
if ($isImage) {
    $stmt = $pdo->prepare('SELECT image_path FROM homepage_banners WHERE banner_id = ?');
    $stmt->execute([$id]);
    $saved = (string) $stmt->fetchColumn();
    if ($method !== 'GET' || $part !== 'banners' || !preg_match('#^homepage/banners/[A-Za-z0-9-]+\.(jpg|png|gif|webp)$#', $saved)
        || !is_file($storage . $saved)) {
        send_json(['message' => 'Image not found.'], 404);
    }
    header('Content-Type: ' . mime_content_type($storage . $saved));
    header('X-Content-Type-Options: nosniff');
    readfile($storage . $saved);
    exit;
}

$settings = fn(): array => $pdo->query('SELECT setting_key, setting_value FROM homepage_settings')->fetchAll(PDO::FETCH_KEY_PAIR);

$banners = function (string $where = '') use ($pdo): array {
    $rows = $pdo->query("SELECT * FROM homepage_banners $where ORDER BY sort_order, banner_id")->fetchAll();
    return array_map(function ($row) {
        $row['is_active'] = (bool) $row['is_active'];
        $row['image_url'] = $row['image_path']
            ? 'http://' . $_SERVER['HTTP_HOST'] . '/api/homepage/banners/' . $row['banner_id'] . '/image'
            : null;
        unset($row['image_path']);
        return $row;
    }, $rows);
};

$tables = ['news' => 'news_id', 'announcements' => 'announcement_id', 'events' => 'event_id']; // table => key

$featured = function (bool $publicOnly = false) use ($pdo, $tables): array {
    $where = $publicOnly ? 'WHERE is_active = 1' : '';
    $items = $pdo->query("SELECT * FROM homepage_featured_items $where ORDER BY sort_order, featured_item_id")->fetchAll();
    $list = [];
    foreach ($items as $item) {
        $table = $item['content_type'];
        $stmt = $pdo->prepare("SELECT * FROM $table WHERE {$tables[$table]} = ?"
            . ($publicOnly ? " AND status = 'published'" : '')
            . ($publicOnly && $table !== 'events' ? ' AND (published_at IS NULL OR DATE(published_at) <= CURDATE())' : '')
            . ($publicOnly && $table === 'announcements' ? ' AND (expires_at IS NULL OR DATE(expires_at) >= CURDATE())' : ''));
        $stmt->execute([$item['content_id']]);
        $item['content'] = $stmt->fetch() ?: null;
        if (!$publicOnly || $item['content']) {
            $list[] = $item;
        }
    }
    return $list;
};

if ($part === 'public' && $method === 'GET') {
    send_json(['data' => ['settings' => (object) $settings(), 'banners' => $banners('WHERE is_active = 1'), 'featured' => $featured(true)]]);
}

// Everything below needs login
$user = require_user($pdo);
if (!in_array($user['role'], ['admin', 'editor', 'author'], true)) {
    send_json(['message' => 'You do not have permission for this action.'], 403);
}
if ($method !== 'GET') {
    check_csrf_header();
}
block_author_write($user);
$raw = file_get_contents('php://input');
if (strlen($raw) > 8 * 1024 * 1024) {
    send_json(['message' => 'The request is too large.'], 413);
}
$in = json_decode($raw, true) ?: [];
$fail = fn(string $message) => send_json(['message' => $message], 422);

if ($method === 'GET') {
    if ($part === '') {
        send_json(['data' => ['settings' => (object) $settings(), 'banners' => $banners(), 'featured' => $featured()]]);
    }
    if ($part === 'settings') {
        send_json(['data' => (object) $settings()]);
    }
    if ($part === 'banners') {
        send_json(['data' => $banners()]);
    }
    if ($part === 'featured') {
        send_json(['data' => $featured()]);
    }
    if (strpos($part, 'content/') === 0) {
        $type = $m[2];
        $fields = ['news' => ['excerpt', 'published_at'], 'announcements' => ['content', 'published_at'],
            'events' => ['description', 'start_at']][$type];
        $rows = $pdo->query("SELECT {$tables[$type]} AS content_id, title, {$fields[0]} AS description,
            {$fields[1]} AS published_at FROM $type WHERE status = 'published' ORDER BY {$fields[1]} DESC LIMIT 100")->fetchAll();
        send_json(['content_type' => $type, 'data' => $rows]);
    }
}

// ---------- Save text settings ----------
if ($part === 'settings' && $method === 'PUT') {
    $new = $in['settings'] ?? null;
    $limits = ['welcome_heading' => 255, 'cta_button_label' => 100, 'university_introduction' => 60000,
        'homepage_description' => 60000, 'call_to_action_text' => 60000, 'featured_content' => 30, 'about_psu' => 60000];
    if (!is_array($new) || !$new || array_diff_key($new, $limits)) {
        $fail('Unsupported or empty Homepage settings.');
    }
    foreach ($new as $key => $value) {
        if ($value !== null && (!is_string($value) || mb_strlen($value) > $limits[$key])) {
            $fail("Check the value of $key.");
        }
        $value = trim((string) $value);
        if ($key === 'featured_content' && !in_array($value, ['', 'latest-news', 'latest-announcements', 'upcoming-events'], true)) {
            $fail('Invalid featured content choice.');
        }
        $new[$key] = $value === '' ? null : ($key === 'about_psu' ? clean_html($value) : $value);
    }
    $stmt = $pdo->prepare('INSERT INTO homepage_settings (setting_key, setting_value, created_at, updated_at)
        VALUES (?, ?, NOW(), NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()');
    foreach ($new as $key => $value) {
        $stmt->execute([$key, $value]);
    }
    send_json(['message' => 'Homepage content saved successfully.', 'data' => (object) $settings()]);
}

// ---------- Banners ----------
$oneBanner = fn(int $bannerId): array => $banners('WHERE banner_id = ' . $bannerId)[0];

// Checks, resizes (1920px max) and saves a banner image
$saveBanner = function (string $dataUrl) use ($storage, $fail): string {
    if (!preg_match('#^data:image/(jpeg|png|gif|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $p)) {
        $fail('The banner image format is invalid.');
    }
    $bytes = base64_decode($p[2], true);
    $info = $bytes === false ? false : @getimagesizefromstring($bytes);
    if (!$info || strlen($bytes) > 5 * 1024 * 1024 || $info[0] * $info[1] > 20000000
        || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        $fail('The banner image is invalid, too large, or over 5 MB.');
    }
    $source = @imagecreatefromstring($bytes);
    if (!$source) {
        $fail('The banner image cannot be read.');
    }
    $scale = min(1, 1920 / max($info[0], $info[1]));
    $w = max(1, (int) round($info[0] * $scale));
    $h = max(1, (int) round($info[1] * $scale));
    $canvas = imagecreatetruecolor($w, $h);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
    $type = substr($info['mime'], 6);
    $name = 'homepage/banners/' . bin2hex(random_bytes(16)) . '.' . ($type === 'jpeg' ? 'jpg' : $type);
    if (!is_dir($storage . 'homepage/banners')) {
        mkdir($storage . 'homepage/banners', 0775, true);
    }
    if (!('image' . $type)($canvas, $storage . $name)) {
        send_json(['message' => 'The banner image could not be saved.'], 500);
    }
    return $name;
};

if ($part === 'banners') {
    $current = null;
    if ($id) {
        $stmt = $pdo->prepare('SELECT * FROM homepage_banners WHERE banner_id = ?');
        $stmt->execute([$id]);
        $current = $stmt->fetch();
        if (!$current) {
            send_json(['message' => 'Banner not found.'], 404);
        }
    }

    if (($method === 'POST' && !$id) || ($method === 'PUT' && $id)) {
        $values = [];
        foreach (['title' => 255, 'subtitle' => 2000, 'button_label' => 100, 'button_url' => 2048] as $key => $max) {
            if (!$id || array_key_exists($key, $in)) {
                $value = trim((string) ($in[$key] ?? ''));
                if (mb_strlen($value) > $max || ($key === 'title' && $value === '')) {
                    $fail("Check the $key.");
                }
                $values[$key] = $value === '' ? null : $value;
            }
        }
        if (!empty($values['button_url'])
            && !preg_match('%^(https?://\S+|mailto:\S+|/\S*|#\S*)$%i', $values['button_url'])) {
            $fail('The button link must start with http://, https://, mailto:, or /.');
        }
        if (isset($in['sort_order']) && $in['sort_order'] !== '') {
            $values['sort_order'] = max(0, (int) $in['sort_order']);
        } elseif (!$id) {
            $values['sort_order'] = (int) $pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM homepage_banners')->fetchColumn();
        }
        if (array_key_exists('is_active', $in)) {
            $values['is_active'] = (int) (bool) $in['is_active'];
        }
        if (!empty($in['image'])) {
            $values['image_path'] = $saveBanner((string) $in['image']);
        } elseif (!$id) {
            $fail('A banner image is required.');
        }
        $values['updated_at'] = date('Y-m-d H:i:s');

        if (!$id) {
            $values['created_at'] = date('Y-m-d H:i:s');
            $columns = implode(', ', array_keys($values));
            $marks = implode(', ', array_fill(0, count($values), '?'));
            $pdo->prepare("INSERT INTO homepage_banners ($columns) VALUES ($marks)")->execute(array_values($values));
            send_json(['message' => 'Banner created successfully.', 'data' => $oneBanner((int) $pdo->lastInsertId())], 201);
        }
        $set = implode(' = ?, ', array_keys($values)) . ' = ?';
        $pdo->prepare("UPDATE homepage_banners SET $set WHERE banner_id = ?")->execute([...array_values($values), $id]);
        if (isset($values['image_path']) && is_file($storage . $current['image_path'])) {
            unlink($storage . $current['image_path']);
        }
        send_json(['message' => 'Banner updated successfully.', 'data' => $oneBanner($id)]);
    }

    if ($method === 'DELETE' && $id) {
        $pdo->prepare('DELETE FROM homepage_banners WHERE banner_id = ?')->execute([$id]);
        if (is_file($storage . $current['image_path'])) {
            unlink($storage . $current['image_path']);
        }
        send_json(['message' => 'Banner deleted successfully.']);
    }
}

// ---------- Featured selections ----------
if ($part === 'featured' && $method === 'PUT') {
    $items = $in['items'] ?? null;
    if (!is_array($items)) {
        $fail('Items are required.');
    }
    foreach ($items as $item) {
        $type = (string) ($item['content_type'] ?? '');
        if (!isset($tables[$type])) {
            $fail('Unsupported featured content type.');
        }
        $stmt = $pdo->prepare("SELECT 1 FROM $type WHERE {$tables[$type]} = ? AND status = 'published'");
        $stmt->execute([(int) ($item['content_id'] ?? 0)]);
        if (!$stmt->fetch() || mb_strlen((string) ($item['section_title'] ?? '')) > 255) {
            $fail('A selected item is not available.');
        }
    }
    $pdo->beginTransaction();
    $pdo->exec('DELETE FROM homepage_featured_items');
    $stmt = $pdo->prepare('INSERT INTO homepage_featured_items
        (content_type, content_id, section_title, sort_order, is_active, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, NOW(), NOW())');
    foreach (array_values($items) as $index => $item) {
        $stmt->execute([$item['content_type'], (int) $item['content_id'], $item['section_title'] ?? null,
            (int) ($item['sort_order'] ?? $index), (int) (bool) ($item['is_active'] ?? true)]);
    }
    $pdo->commit();
    send_json(['message' => 'Featured sections saved successfully.', 'data' => $featured()]);
}

send_json(['message' => 'Not found.'], 404);
