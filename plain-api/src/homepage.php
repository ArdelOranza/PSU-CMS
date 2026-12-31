<?php
declare(strict_types=1);

// Plain PHP version of HomepageManagementController.

/** Homepage Content Editor fields => maximum length (null = no limit). */
const HOMEPAGE_SETTINGS = [
    'welcome_heading' => 255,
    'cta_button_label' => 100,
    'university_introduction' => null,
    'homepage_description' => null,
    'call_to_action_text' => null,
    'featured_content' => null,
    'about_psu' => null,
];

/** content type => [table, id column] */
const FEATURED_TYPES = [
    'news' => ['news', 'news_id'],
    'announcements' => ['announcements', 'announcement_id'],
    'events' => ['events', 'event_id'],
];

/** Error for an optional text value, or null if it is fine. */
function optionalText(string $label, mixed $value, ?int $max): ?string
{
    if ($value === null) {
        return null;
    }
    if (!is_string($value)) {
        return "The $label field must be a string.";
    }
    return $max !== null && mb_strlen($value) > $max
        ? "The $label field must not be greater than $max characters." : null;
}

function isWholeNumber(mixed $value, int $min): bool
{
    return filter_var($value, FILTER_VALIDATE_INT) !== false && (int) $value >= $min;
}

function isBoolValue(mixed $value): bool
{
    return in_array($value, [true, false, 0, 1, '0', '1'], true);
}

function homepageSettings(): array
{
    return query('SELECT setting_key, setting_value FROM homepage_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
}

function bannerImagePath(string $path): string
{
    return "/storage/$path";
}

function bannerJson(array $row): array
{
    $row['is_active'] = (bool) $row['is_active'];
    // An inactive banner's picture is for signed-in staff only.
    $view = $row['is_active'] ? 'image' : 'preview';
    $row['image_url'] = $row['image_path'] ? baseUrl() . "/api/homepage/banners/{$row['banner_id']}/$view" : null;
    unset($row['image_path']);
    return $row;
}

const BANNER_SELECT = 'SELECT banner_id, title, subtitle, image_path, button_label, button_url, sort_order,
    is_active, created_at, updated_at FROM homepage_banners';

function bannerList(bool $activeOnly = false): array
{
    $where = $activeOnly ? ' WHERE is_active = 1' : '';
    return array_map('bannerJson', query(BANNER_SELECT . $where . ' ORDER BY sort_order, banner_id')->fetchAll());
}

function findBanner(int $id): array
{
    return query(BANNER_SELECT . ' WHERE banner_id = ?', [$id])->fetch() ?: fail(404, 'Banner not found.');
}

function featuredItems(bool $activeOnly = false): array
{
    $where = $activeOnly ? ' WHERE is_active = 1' : '';
    $items = query("SELECT * FROM homepage_featured_items$where ORDER BY sort_order, featured_item_id")->fetchAll();

    $items = array_map(function (array $item) use ($activeOnly) {
        [$table, $key] = FEATURED_TYPES[$item['content_type']];
        $content = query("SELECT * FROM $table WHERE $key = ?", [$item['content_id']])->fetch() ?: null;
        if ($activeOnly && $content && !isPublicContent($item['content_type'], $content)) {
            $content = null;
        }
        $item['content'] = $content;
        return $item;
    }, $items);

    // The public gets no placeholder for a withdrawn item; the CMS still lists it.
    return $activeOnly ? array_values(array_filter($items, fn (array $i) => $i['content'] !== null)) : $items;
}

function isPublicContent(string $type, array $row): bool
{
    return match ($type) {
        'news' => isCurrent((string) $row['status'], $row['published_at'], null),
        'announcements' => isCurrent((string) $row['status'], $row['published_at'], $row['expires_at']),
        default => $row['status'] === 'published',
    };
}

function homepageIndex(array $user): never
{
    respond(['data' => ['settings' => homepageSettings(), 'banners' => bannerList(), 'featured' => featuredItems()]]);
}

/** Public website data: no sign-in. */
function publicHomepage(): never
{
    respond(['data' => [
        'settings' => homepageSettings(),
        'banners' => bannerList(true),
        'featured' => featuredItems(true),
    ]]);
}

function getHomepageSettings(array $user): never
{
    respond(['data' => homepageSettings()]);
}

/** Keep simple formatting only; links keep just an http(s) or mailto address. */
function sanitizeHomepageText(string $html): string
{
    $clean = preg_replace('#<(script|style|iframe|object|embed|template)\b.*?</\1\s*>#is', '', $html) ?? $html;
    $clean = strip_tags($clean, '<p><br><strong><b><em><i><u><ul><ol><li><a><div>');
    $clean = preg_replace_callback('/<a\b([^>]*)>/i', static function (array $m): string {
        if (preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[1], $href)) {
            $url = html_entity_decode(trim($href[1] !== '' ? $href[1] : ($href[2] ?? '')));
            if (preg_match('#^(https?://[^\s<>"\']+|mailto:[^\s<>"\']+)$#i', $url)) {
                return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" rel="noopener noreferrer">';
            }
        }
        return '<a>';
    }, $clean) ?? $clean;
    $clean = preg_replace('/<(p|br|strong|b|em|i|u|ul|ol|li|div)\b[^>]*>/i', '<$1>', $clean) ?? $clean;

    return trim($clean);
}

function saveHomepageSettings(array $user): never
{
    $settings = input()['settings'] ?? null;
    if (!is_array($settings) || !$settings) {
        invalid(['settings' => 'The settings field is required.']);
    }
    $unknown = array_diff(array_keys($settings), array_keys(HOMEPAGE_SETTINGS));
    if ($unknown) {
        invalid(['settings' => 'Unsupported Homepage setting: ' . implode(', ', $unknown)]);
    }

    $errors = [];
    foreach ($settings as $key => $value) {
        $settings[$key] = $value = clean($value);
        $error = optionalText("settings.$key", $value, HOMEPAGE_SETTINGS[$key]);
        if (!$error && $key === 'featured_content' && $value !== null
            && !in_array($value, ['latest-news', 'latest-announcements', 'upcoming-events'], true)) {
            $error = 'The selected settings.featured_content is invalid.';
        }
        if ($error) {
            $errors["settings.$key"] = $error;
        }
    }
    if ($errors) {
        invalid($errors);
    }
    if (isset($settings['about_psu'])) {
        $settings['about_psu'] = sanitizeHomepageText($settings['about_psu']);
    }

    db()->beginTransaction();
    foreach ($settings as $key => $value) {
        if (value('SELECT 1 FROM homepage_settings WHERE setting_key = ?', [$key])) {
            query('UPDATE homepage_settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?',
                [$value, now(), $key]);
        } else {
            query('INSERT INTO homepage_settings (setting_key, setting_value, created_at, updated_at)
                   VALUES (?, ?, ?, ?)', [$key, $value, now(), now()]);
        }
    }
    db()->commit();

    respond(['message' => 'Homepage content saved successfully.', 'data' => homepageSettings()]);
}

function getBanners(array $user): never
{
    respond(['data' => bannerList()]);
}

/**
 * Validated banner columns from the request. When updating, only the fields
 * that were sent are checked and returned. 'image' is returned as sent.
 */
function bannerFields(bool $updating): array
{
    $input = input();
    $values = [];
    $errors = [];
    foreach (['title' => 255, 'subtitle' => 2000, 'button_label' => 100, 'button_url' => 2048] as $name => $max) {
        if ($updating && !array_key_exists($name, $input)) {
            continue;
        }
        $value = clean($input[$name] ?? null);
        $label = str_replace('_', ' ', $name);
        if ($name === 'title' && $value === null) {
            $errors[$name] = 'The title field is required.';
        } elseif ($error = optionalText($label, $value, $max)) {
            $errors[$name] = $error;
        } elseif ($name === 'button_url' && $value !== null
            && !preg_match('#^(https?://[^\s]+|mailto:[^\s]+|/[^\s]*|\#[^\s]*)$#i', $value)) {
            $errors[$name] = 'The button link must start with http://, https://, mailto:, or /.';
        }
        $values[$name] = $value;
    }

    if (array_key_exists('sort_order', $input)) {
        $order = clean($input['sort_order']);
        if ($order === null && !$updating) {
            // Left empty on a new banner: it goes last.
        } elseif (!isWholeNumber($order, 0)) {
            $errors['sort_order'] = 'The sort order field must be a whole number of 0 or more.';
        } else {
            $values['sort_order'] = (int) $order;
        }
    }
    if (array_key_exists('is_active', $input)) {
        if (!isBoolValue($input['is_active'])) {
            $errors['is_active'] = 'The is active field must be true or false.';
        }
        $values['is_active'] = (int) (bool) $input['is_active'];
    }

    $image = clean($input['image'] ?? null);
    if ($image === null && !$updating) {
        $errors['image'] = 'The image field is required.';
    } elseif ($image !== null && (!is_string($image) || strlen($image) > 7500000)) {
        $errors['image'] = 'The banner image is invalid or exceeds 5 MB.';
    }
    if ($errors) {
        invalid($errors);
    }
    $values['image'] = $image;
    return $values;
}

/** Validate, re-encode (removes hidden payloads) and save a banner image. */
function storeBannerImage(string $dataUrl): string
{
    if (!preg_match('#^data:image/(jpeg|png|gif|webp);base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $matches)) {
        invalid(['image' => 'The banner image format is invalid.']);
    }
    $bytes = base64_decode($matches[2], true);
    if ($bytes === false || strlen($bytes) > 5 * 1024 * 1024) {
        invalid(['image' => 'The banner image is invalid or exceeds 5 MB.']);
    }
    if (!function_exists('imagecreatefromstring') || !class_exists('finfo')) {
        fail(503, 'Image processing support is unavailable on this server.');
    }
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    $info = @getimagesizefromstring($bytes);
    if (!isset($extensions[$mime]) || $info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 20000000) {
        invalid(['image' => 'The banner image type or dimensions are not allowed.']);
    }
    $source = @imagecreatefromstring($bytes);
    if ($source === false) {
        invalid(['image' => 'The banner image cannot be decoded.']);
    }

    // Shrink so the longest side is at most 1920 pixels.
    $width = imagesx($source);
    $height = imagesy($source);
    $scale = min(1, 1920 / max($width, $height));
    $newWidth = max(1, (int) round($width * $scale));
    $newHeight = max(1, (int) round($height * $scale));
    $canvas = imagecreatetruecolor($newWidth, $newHeight);
    imagealphablending($canvas, false);
    imagesavealpha($canvas, true);
    imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

    $root = __DIR__ . '/../../plain-api/storage/uploads/public';
    $path = 'homepage/banners/' . bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!is_dir("$root/homepage/banners")) {
        mkdir("$root/homepage/banners", 0775, true);
    }
    $saved = match ($mime) {
        'image/jpeg' => imagejpeg($canvas, "$root/$path", 85),
        'image/png' => imagepng($canvas, "$root/$path"),
        'image/gif' => imagegif($canvas, "$root/$path"),
        default => imagewebp($canvas, "$root/$path", 85),
    };
    if (!$saved) {
        fail(500, 'The banner image could not be stored.');
    }
    return $path;
}

function deleteBannerImage(?string $path): void
{
    if ($path && ($file = storedFile(bannerImagePath($path)))) {
        unlink($file);
    }
}

function addBanner(array $user): never
{
    $fields = bannerFields(false);
    $path = storeBannerImage($fields['image']);
    try {
        query(
            'INSERT INTO homepage_banners (title, subtitle, image_path, button_label, button_url, sort_order,
                                           is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$fields['title'], $fields['subtitle'], $path, $fields['button_label'], $fields['button_url'],
             $fields['sort_order'] ?? (int) value('SELECT MAX(sort_order) FROM homepage_banners') + 1,
             $fields['is_active'] ?? 1, now(), now()]
        );
    } catch (Throwable $e) {
        deleteBannerImage($path);
        throw $e;
    }
    $id = (int) db()->lastInsertId();

    respond(['message' => 'Banner created successfully.', 'data' => bannerJson(findBanner($id))], 201);
}

function updateBanner(array $user, int $id): never
{
    $banner = findBanner($id);
    $fields = bannerFields(true);
    $image = $fields['image'];
    unset($fields['image']);
    if ($image !== null) {
        $fields['image_path'] = storeBannerImage($image);
    }

    if ($fields) {
        $fields['updated_at'] = now();
        $set = implode(', ', array_map(fn ($column) => "$column = ?", array_keys($fields)));
        try {
            query("UPDATE homepage_banners SET $set WHERE banner_id = ?", [...array_values($fields), $id]);
        } catch (Throwable $e) {
            deleteBannerImage($fields['image_path'] ?? null);
            throw $e;
        }
    }
    if (isset($fields['image_path'])) {
        deleteBannerImage($banner['image_path']);
    }

    respond(['message' => 'Banner updated successfully.', 'data' => bannerJson(findBanner($id))]);
}

function deleteBanner(array $user, int $id): never
{
    $banner = findBanner($id);
    query('DELETE FROM homepage_banners WHERE banner_id = ?', [$id]);
    deleteBannerImage($banner['image_path']);
    respond(['message' => 'Banner deleted successfully.']);
}

/** Public banner image: active banners only. */
function bannerImage(int $id): never
{
    sendBannerImage($id, true);
}

/** Signed-in preview of any banner image. */
function cmsBannerImage(array $user, int $id): never
{
    session_write_close();
    sendBannerImage($id, false);
}

function sendBannerImage(int $id, bool $publicOnly): never
{
    $path = value('SELECT image_path FROM homepage_banners WHERE banner_id = ?'
        . ($publicOnly ? ' AND is_active = 1' : ''), [$id]);
    $file = $path ? storedFile(bannerImagePath($path)) : null;
    if (!$file) {
        fail(404, 'Banner image not found.');
    }
    header('Content-Type: ' . (class_exists('finfo')
        ? (new finfo(FILEINFO_MIME_TYPE))->file($file) : 'application/octet-stream'));
    header('Cache-Control: ' . ($publicOnly ? 'public, max-age=300' : 'no-store, private'));
    header('Cross-Origin-Resource-Policy: cross-origin');
    readfile($file);
    exit;
}

/** Published content that can be picked for a featured section. */
function contentOptions(array $user, string $type): never
{
    $sql = match ($type) {
        'news' => "SELECT news_id AS content_id, title, excerpt AS description, published_at FROM news",
        'announcements' => "SELECT announcement_id AS content_id, title, content AS description, published_at
                            FROM announcements",
        'events' => "SELECT event_id AS content_id, title, description, start_at AS published_at FROM events",
        default => fail(404, 'Unsupported content type.'),
    };
    respond([
        'content_type' => $type,
        'data' => pageRows("$sql WHERE status = 'published' ORDER BY published_at DESC, content_id DESC"),
    ]);
}

function getFeatured(array $user): never
{
    respond(['data' => featuredItems()]);
}

function saveFeatured(array $user): never
{
    $input = input();
    if (!array_key_exists('items', $input) || !is_array($input['items'])) {
        invalid(['items' => 'The items field must be a list.']);
    }

    $items = [];
    $errors = [];
    foreach ($input['items'] as $index => $raw) {
        $item = is_array($raw) ? array_map('clean', $raw) : [];
        $type = $item['content_type'] ?? null;
        if (!is_string($type) || !isset(FEATURED_TYPES[$type])) {
            $errors["items.$index.content_type"] = "The selected items.$index.content_type is invalid.";
        }
        if (!isWholeNumber($item['content_id'] ?? null, 1)) {
            $errors["items.$index.content_id"] = "The items.$index.content_id field must be a whole number of 1 or more.";
        }
        if ($error = optionalText("items.$index.section_title", $item['section_title'] ?? null, 255)) {
            $errors["items.$index.section_title"] = $error;
        }
        if (isset($item['sort_order']) && !isWholeNumber($item['sort_order'], 0)) {
            $errors["items.$index.sort_order"] = "The items.$index.sort_order field must be a whole number of 0 or more.";
        }
        if (array_key_exists('is_active', $item) && !isBoolValue($item['is_active'])) {
            $errors["items.$index.is_active"] = "The items.$index.is_active field must be true or false.";
        }
        $items[$index] = $item;
    }
    if ($errors) {
        invalid($errors);
    }
    foreach ($items as $index => $item) {
        [$table, $key] = FEATURED_TYPES[$item['content_type']];
        if (!value("SELECT 1 FROM $table WHERE $key = ? AND status = 'published'", [(int) $item['content_id']])) {
            invalid(["items.$index.content_id" => "Selected {$item['content_type']} record does not exist."]);
        }
    }

    db()->beginTransaction();
    query('DELETE FROM homepage_featured_items');
    foreach (array_values($items) as $position => $item) {
        query(
            'INSERT INTO homepage_featured_items (content_type, content_id, section_title, sort_order,
                                                  is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$item['content_type'], (int) $item['content_id'], $item['section_title'] ?? null,
             (int) ($item['sort_order'] ?? $position), (int) (bool) ($item['is_active'] ?? true), now(), now()]
        );
    }
    db()->commit();

    respond(['message' => 'Featured sections saved successfully.', 'data' => featuredItems()]);
}
