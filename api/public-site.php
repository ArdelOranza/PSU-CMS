<?php
// Public options, media list, search, and health check (no login)

if ($method !== 'GET' || !in_array($path, ['/api/public/options', '/api/public/media', '/api/public/search', '/api/health'], true)) {
    return;
}
$all = fn(string $sql): array => $pdo->query($sql)->fetchAll();
$base = api_base_url();

if ($path === '/api/health') {
    require_user($pdo);
    send_json(['status' => 'ok', 'database' => $pdo->query('SELECT DATABASE()')->fetchColumn()]);
}

if ($path === '/api/public/options') {
    $s = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    $order = json_decode((string) ($s['homepage_section_order'] ?? ''), true);
    $count = fn(string $table): int => (int) $pdo->query("SELECT COUNT(*) FROM $table WHERE status = 'active'")->fetchColumn();
    send_json([
        'theme' => ['theme' => $s['theme_preset'] ?? 'classic', 'primary' => $s['theme_primary'] ?? '',
            'secondary' => $s['theme_secondary'] ?? '', 'font' => $s['theme_font'] ?? 'inter'],
        'layout' => ['header' => $s['header_layout'] ?? 'logo-center', 'footer' => $s['footer_layout'] ?? 'three-columns',
            'menu' => $s['menu_layout'] ?? 'primary',
            'order' => is_array($order) && $order ? array_values($order) : ['banner', 'featured_news', 'announcements', 'events', 'about']],
        'campuses' => $all("SELECT campus_id AS id, name FROM campuses WHERE status = 'active' ORDER BY name"),
        'departments' => $all("SELECT department_id AS id, name, college_id AS collegeId FROM departments WHERE status = 'active' ORDER BY name"),
        'newsCategories' => $all('SELECT category_id AS id, name FROM news_categories ORDER BY name'),
        'announcementCategories' => $all('SELECT category_id AS id, name FROM announcement_categories ORDER BY name'),
        'eventCategories' => $all('SELECT category_id AS id, name FROM event_categories ORDER BY name'),
        'documentCategories' => $all('SELECT category_id AS id, name FROM document_categories ORDER BY name'),
        'stats' => ['colleges' => $count('colleges'), 'departments' => $count('departments'),
            'programs' => $count('programs'), 'faculty' => $count('faculty_staff')],
    ]);
}

if ($path === '/api/public/media') {
    $like = '%' . addcslashes(trim((string) ($_GET['q'] ?? '')), '%_\\') . '%';
    $stmt = $pdo->prepare("SELECT media_id AS id, file_name AS fileName, COALESCE(title, '') AS title, mime_type AS mimeType,
        file_size AS fileSize, COALESCE(alt_text, '') AS altText, COALESCE(caption, '') AS caption,
        COALESCE(description, '') AS description, created_at AS createdAt, file_path FROM media
        WHERE mime_type IN ('image/jpeg', 'image/png', 'image/gif', 'image/webp')
        AND (file_name LIKE ? OR COALESCE(title, '') LIKE ? OR COALESCE(alt_text, '') LIKE ? OR COALESCE(caption, '') LIKE ?)
        ORDER BY media_id DESC LIMIT 100");
    $stmt->execute([$like, $like, $like, $like]);
    send_json(array_map(function (array $r) use ($base): array {
        $saved = (string) $r['file_path'];
        unset($r['file_path']);
        $file = __DIR__ . '/../storage/app/public/' . preg_replace('#^/storage/#', '', $saved);
        $r['available'] = strpos($saved, '/storage/') === 0 && is_file($file);
        $r['url'] = $base . 'public/media/' . $r['id'];
        return $r;
    }, $stmt->fetchAll()));
}

// ---------- Search ----------
$q = trim((string) ($_GET['q'] ?? ''));
$terms = preg_split('/\s+/', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY);
// keep items where every word is found, 25 max
$filter = function (array $items, array $keys) use ($terms): array {
    $found = array_filter($items, function ($item) use ($terms, $keys) {
        $text = mb_strtolower(strip_tags(implode(' ', array_map(fn($k) => (string) ($item[$k] ?? ''), $keys))));
        foreach ($terms as $term) {
            if (strpos($text, $term) === false) {
                return false;
            }
        }
        return true;
    });
    return array_slice(array_values($found), 0, 25);
};

$news = array_map('news_json', $all(NEWS_SQL . " WHERE n.status = 'published' ORDER BY n.published_at DESC LIMIT 100"));
$today = date('Y-m-d');
$announcements = array_map(fn($r) => announcement_json($r, true), $all(ANN_SQL . " WHERE a.status = 'published'
    AND (a.published_at IS NULL OR DATE(a.published_at) <= '$today') AND (a.expires_at IS NULL OR DATE(a.expires_at) >= '$today')
    ORDER BY a.published_at DESC LIMIT 100"));
$events = array_map('event_json', $all("SELECT e.*, ec.name AS category_name, cp.name AS campus_name FROM events e
    JOIN event_categories ec ON ec.category_id = e.category_id LEFT JOIN campuses cp ON cp.campus_id = e.campus_id
    WHERE e.status = 'published' ORDER BY e.start_at LIMIT 100"));
$faculty = $all("SELECT f.faculty_id AS id, TRIM(CONCAT_WS(' ', f.first_name, f.middle_name, f.last_name)) AS name,
    f.position, d.name AS department, c.name AS college, cp.name AS campus, f.email, f.biography, f.status,
    f.photo_media_id AS photoMediaId FROM faculty_staff f
    LEFT JOIN departments d ON d.department_id = f.department_id LEFT JOIN colleges c ON c.college_id = d.college_id
    LEFT JOIN campuses cp ON cp.campus_id = f.campus_id WHERE f.status = 'active' ORDER BY f.last_name LIMIT 100");
foreach ($faculty as &$person) {
    $person['photoUrl'] = $person['photoMediaId'] ? $base . 'public/media/' . $person['photoMediaId'] : '';
}
unset($person);
$documents = array_map(function ($d) use ($base) {
    $saved = (string) ($d['file_path'] ?? '');
    $file = __DIR__ . '/../storage/app/'
        . (strpos($saved, 'private/') === 0 ? $saved : 'public/' . preg_replace('#^/storage/#', '', $saved));
    $available = (strpos($saved, 'private/') === 0 || strpos($saved, '/storage/') === 0) && is_file($file);
    return ['id' => (int) $d['document_id'], 'title' => $d['title'] ?? '', 'fileName' => $d['file_name'],
        'mimeType' => $d['mime_type'], 'fileSize' => (int) $d['file_size'], 'description' => $d['description'] ?? '',
        'categoryName' => $d['category_name'] ?? 'Uncategorized', 'createdAt' => $d['created_at'],
        'accessLevel' => 'public', 'available' => $available,
        'url' => $base . 'public/documents/' . $d['document_id']];
}, $all("SELECT d.*, c.name AS category_name FROM documents d
    LEFT JOIN document_categories c ON c.category_id = d.category_id
    WHERE d.access_level = 'public' ORDER BY d.document_id DESC LIMIT 100"));

send_json([
    'query' => $q,
    'news' => $filter($news, ['title', 'shortDescription', 'content', 'category', 'campus', 'author']),
    'announcements' => $filter($announcements, ['title', 'content', 'category', 'campus', 'author']),
    'events' => $filter($events, ['title', 'description', 'venue', 'organizer', 'categoryName', 'campus']),
    'faculty' => $filter($faculty, ['name', 'position', 'department', 'college', 'campus', 'email', 'biography']),
    'documents' => $filter($documents, ['title', 'fileName', 'description', 'categoryName']),
]);
