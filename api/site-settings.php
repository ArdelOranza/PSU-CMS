<?php
// Site settings (admin only): read and save key/value pairs

if ($path !== '/api/site-settings' || !in_array($method, ['GET', 'PUT'], true)) {
    return;
}
$user = require_user($pdo);
if ($user['role'] !== 'admin') {
    send_json(['message' => 'You do not have permission for this action.'], 403);
}
$sections = ['banner', 'featured_news', 'announcements', 'events', 'about'];

$settings = function () use ($pdo): array {
    $all = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    if (isset($all['homepage_section_order'])) {
        $order = json_decode((string) $all['homepage_section_order'], true);
        if (is_array($order)) {
            $all['homepage_section_order'] = $order;
        }
    }
    return $all;
};

if ($method === 'GET') {
    send_json(['data' => (object) $settings()]);
}

check_csrf_header();
$in = json_decode(file_get_contents('php://input'), true) ?: [];
$new = $in['settings'] ?? null;
$fail = fn(string $message) => send_json(['message' => $message], 422);

$maxLength = ['website_name' => 150, 'website_url' => 255, 'website_description' => 2000, 'university_name' => 150,
    'official_address' => 255, 'contact_number' => 30, 'official_email' => 150, 'facebook_url' => 255, 'twitter_url' => 255];
$choices = [
    'default_language' => ['English', 'Filipino', 'Spanish'],
    'header_layout' => ['logo-left', 'logo-center'],
    'footer_layout' => ['three-columns', 'two-columns', 'simple'],
    'menu_layout' => ['primary', 'compact'],
    'theme_preset' => ['classic', 'light', 'dark'],
    'theme_font' => ['inter', 'system', 'serif'],
];
$others = ['time_zone', 'logo_media_id', 'homepage_section_order', 'theme_primary', 'theme_secondary'];

if (!is_array($new) || !$new) {
    $fail('No settings to save.');
}
foreach ($new as $key => $value) {
    if ($key === 'homepage_section_order') {
        if (!is_array($value) || count($value) !== 5 || array_diff($sections, $value)) {
            $fail('The section order must list all 5 sections once.');
        }
        $new[$key] = json_encode(array_values($value));
        continue;
    }
    if (!isset($maxLength[$key]) && !isset($choices[$key]) && !in_array($key, $others, true)) {
        $fail("Unsupported site setting: $key");
    }
    $value = trim((string) (is_array($value) ? '' : $value));
    if ($value === '') {
        if ($key === 'default_language' || $key === 'time_zone') {
            $fail("$key is required.");
        }
        $new[$key] = null;
        continue;
    }
    $isUrl = substr($key, -4) === '_url';
    $bad = (isset($maxLength[$key]) && mb_strlen($value) > $maxLength[$key])
        || (isset($choices[$key]) && !in_array($value, $choices[$key], true))
        || ($isUrl && (!filter_var($value, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $value)))
        || ($key === 'official_email' && !filter_var($value, FILTER_VALIDATE_EMAIL))
        || ($key === 'time_zone' && !in_array($value, timezone_identifiers_list(), true))
        || (strpos($key, 'theme_p') === 0 && $key !== 'theme_preset' && !preg_match('/^#[0-9A-Fa-f]{6}$/', $value))
        || ($key === 'theme_secondary' && !preg_match('/^#[0-9A-Fa-f]{6}$/', $value));
    if (!$bad && $key === 'logo_media_id') {
        $stmt = $pdo->prepare('SELECT 1 FROM media WHERE media_id = ?');
        $stmt->execute([(int) $value]);
        $bad = !$stmt->fetch();
    }
    if ($bad) {
        $fail("Check the value of $key.");
    }
    $new[$key] = $value;
}

$stmt = $pdo->prepare('INSERT INTO site_settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW())
    ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()');
foreach ($new as $key => $value) {
    $stmt->execute([$key, $value]);
}
send_json(['message' => 'Site settings saved.', 'data' => (object) $settings()]);
