<?php
declare(strict_types=1);

// Plain PHP version of SiteSettingsController.

const LAYOUT_SECTIONS = ['banner', 'featured_news', 'announcements', 'events', 'about'];

function settingsMap(): array
{
    $settings = query('SELECT setting_key, setting_value FROM site_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    if (isset($settings['homepage_section_order'])) {
        $order = json_decode((string) $settings['homepage_section_order'], true);
        if (is_array($order)) {
            $settings['homepage_section_order'] = $order;
        }
    }
    return $settings;
}

/** Error message for one setting, or null if the value is fine. */
function settingError(string $key, mixed $value): ?string
{
    if ($key === 'homepage_section_order') {
        $valid = is_array($value) && count($value) === 5;
        if ($valid) {
            $sorted = array_values($value);
            $expected = LAYOUT_SECTIONS;
            sort($sorted);
            sort($expected);
            $valid = $sorted === $expected;
        }
        return $valid ? null : 'The homepage sections must list each section once.';
    }

    if ($value === null) {
        return in_array($key, ['default_language', 'time_zone'], true) ? "The $key field is required." : null;
    }

    $text = fn (int $max) => is_string($value) && mb_strlen($value) <= $max;
    $oneOf = fn (string ...$options) => in_array($value, $options, true);
    $url = fn () => $text(255) && filter_var($value, FILTER_VALIDATE_URL) !== false
        && preg_match('~^https?://~i', $value) === 1;

    $valid = match ($key) {
        'website_name', 'university_name' => $text(150),
        'website_description' => $text(2000),
        'official_address' => $text(255),
        'contact_number' => $text(30),
        'website_url', 'facebook_url', 'twitter_url' => $url(),
        'official_email' => $text(150) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
        'default_language' => $oneOf('English', 'Filipino', 'Spanish'),
        'time_zone' => is_string($value) && in_array($value, DateTimeZone::listIdentifiers(), true),
        'logo_media_id' => filter_var($value, FILTER_VALIDATE_INT) !== false
            && (bool) value('SELECT 1 FROM media WHERE media_id = ?', [(int) $value]),
        'header_layout' => $oneOf('logo-left', 'logo-center'),
        'footer_layout' => $oneOf('three-columns', 'two-columns', 'simple'),
        'menu_layout' => $oneOf('primary', 'compact'),
        'theme_preset' => $oneOf('classic', 'light', 'dark'),
        'theme_primary', 'theme_secondary' => is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $value) === 1,
        'theme_font' => $oneOf('inter', 'system', 'serif'),
        default => false,
    };
    return $valid ? null : "The $key value is invalid.";
}

function showSettings(array $user): never
{
    respond(['data' => settingsMap()]);
}

function updateSettings(array $user): never
{
    $settings = input()['settings'] ?? null;
    if (!is_array($settings) || !$settings) {
        invalid(['settings' => 'The settings field is required.']);
    }

    $errors = [];
    foreach ($settings as $key => $value) {
        // Laravel trimmed strings and turned empty ones into null.
        if (is_string($value)) {
            $value = trim($value);
            $settings[$key] = $value === '' ? null : $value;
        }
        if ($error = settingError((string) $key, $settings[$key])) {
            $errors["settings.$key"] = $error;
        }
    }
    if ($errors) {
        invalid($errors);
    }

    db()->beginTransaction();
    foreach ($settings as $key => $value) {
        if ($key === 'homepage_section_order') {
            $value = json_encode(array_values($value), JSON_THROW_ON_ERROR);
        }
        query(
            'INSERT INTO site_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
            [$key, $value, now()]
        );
    }
    db()->commit();

    respond(['message' => 'Site settings saved.', 'data' => settingsMap()]);
}
