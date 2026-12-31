<?php
/**
 * Tests for api/: private files, author limits and public visibility.
 *
 *   php tests/api_folder_test.php [path/to/psu_cms_admin.sql]
 *
 * Needs PHP 8.1+ (curl, pdo_mysql, mbstring, fileinfo, gd) and MySQL/MariaDB as root with no
 * password on 127.0.0.1. It drops and recreates the database `psu_cms_apifolder_test`.
 * The API runs from a temporary copy.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const DB = 'psu_cms_apifolder_test';
const PASS = 'correct-horse-battery';
$root = dirname(__DIR__);

$pdo = new PDO('mysql:host=127.0.0.1;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP DATABASE IF EXISTS ' . DB);
$pdo->exec('CREATE DATABASE ' . DB);
$pdo->exec('USE ' . DB);
$import = $pdo->query(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($argv[1] ?? "$root/database/psu_cms_admin.sql")));
while ($import->nextRowset()) {
}
$import->closeCursor();

$run = function (string $sql, array $p = []) use ($pdo): int {
    $pdo->prepare($sql)->execute($p);
    return (int) $pdo->lastInsertId();
};
$value = function (string $sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};

$campus = $value('SELECT campus_id FROM campuses LIMIT 1')
    ?: $run("INSERT INTO campuses (code, name, is_main, status) VALUES ('T', 'Test', 1, 'active')");
foreach (['admin' => 'Administrator', 'editor' => 'Editor', 'author' => 'Author'] as $key => $role) {
    $find = $pdo->prepare('SELECT role_id FROM roles WHERE name = ?');
    $find->execute([$role]);
    $roleId = $find->fetchColumn() ?: $run('INSERT INTO roles (name) VALUES (?)', [$role]);
    $run('INSERT INTO users (role_id, role, campus_id, username, first_name, last_name, full_name, email, password_hash, status)
        VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)', [$roleId, $campus, "t_$key", $key, 'Test', "$key Test",
        "$key@test.local", password_hash(PASS, PASSWORD_DEFAULT), 'active']);
}

function copyTree(string $from, string $to): void
{
    mkdir($to, 0775, true);
    foreach (array_diff(scandir($from), ['.', '..']) as $n) {
        is_dir("$from/$n") ? copyTree("$from/$n", "$to/$n") : copy("$from/$n", "$to/$n");
    }
}
$work = sys_get_temp_dir() . '/psu-apifolder-' . bin2hex(random_bytes(6));
copyTree("$root/api", "$work/api");
mkdir("$work/laravel-admin-api/storage/app", 0775, true);
file_put_contents("$work/config.php", '<?php return ' . var_export(
    ['db_host' => '127.0.0.1', 'db_name' => DB, 'db_user' => 'root', 'db_pass' => ''], true) . ';');
$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$work/api/index.php"],
    [1 => ['file', "$work/log", 'w'], 2 => ['file', "$work/log", 'a']], $pipes, "$work/api");
register_shutdown_function(function () use ($server, $work) {
    proc_terminate($server);
    exec('rm -rf ' . escapeshellarg($work));
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}

final class Client
{
    private CurlHandle $curl;
    private string $token = '';

    public function __construct(private int $port)
    {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 15]);
    }

    public function send(string $method, string $path, ?array $body = null): array
    {
        curl_setopt_array($this->curl, [CURLOPT_URL => "http://127.0.0.1:{$this->port}/api$path",
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-TOKEN: {$this->token}"]]);
        $raw = (string) curl_exec($this->curl);
        $data = json_decode($raw, true) ?? $raw;
        if (is_array($data) && isset($data['csrfToken'])) {
            $this->token = $data['csrfToken'];
        }
        return [curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), $data];
    }
}

$passed = $failed = 0;
function check(string $name, bool $ok, mixed $got = null): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . ($ok || $got === null ? '' : '  -> ' . substr((string) json_encode($got, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 0, 200)) . "\n";
}
function status(string $name, array $response, int $want): void
{
    check("$name ($want)", $response[0] === $want, $response);
}
function ids(mixed $rows): array
{
    return is_array($rows) ? array_column($rows, 'id') : [];
}

$clients = [];
foreach (['visitor', 'admin', 'editor', 'author'] as $who) {
    $c = $clients[$who] = new Client($port);
    if ($who !== 'visitor') {
        $c->send('GET', '/auth/csrf');
        status("$who signs in", $c->send('POST', '/auth/login', ['email' => "$who@test.local", 'password' => PASS]), 200);
    }
}
['visitor' => $visitor, 'admin' => $admin, 'editor' => $editor, 'author' => $author] = $clients;

$pdf = 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
$img = imagecreatetruecolor(4, 4);
ob_start();
imagepng($img);
$png = 'data:image/png;base64,' . base64_encode(ob_get_clean());
$newsCat = (int) ($value('SELECT category_id FROM news_categories LIMIT 1')
    ?: $run("INSERT INTO news_categories (name, slug) VALUES ('T', 't')"));
$annCat = (int) ($value('SELECT category_id FROM announcement_categories LIMIT 1')
    ?: $run("INSERT INTO announcement_categories (name) VALUES ('T')"));
$eventCat = (int) ($value('SELECT category_id FROM event_categories LIMIT 1')
    ?: $run("INSERT INTO event_categories (name) VALUES ('T')"));

echo "\n-- Private files --\n";
$upload = fn(Client $c, array $extra) => $c->send('POST', '/documents', $extra + ['fileName' => 'secretfile.pdf', 'data' => $pdf]);
foreach (['chosen private' => ['accessLevel' => 'private'], 'nothing chosen' => []] as $label => $extra) {
    [, $doc] = $upload($admin, $extra);
    check("$label is saved as private", ($doc['accessLevel'] ?? '') === 'private', $doc);
    status("visitor downloads it, $label", $visitor->send('GET', "/public/documents/{$doc['id']}"), 404);
    status("staff downloads it, $label", $admin->send('GET', "/documents/{$doc['id']}"), 200);
}
[, $open] = $upload($admin, ['accessLevel' => 'public']);
status('chosen public can be downloaded', $visitor->send('GET', "/public/documents/{$open['id']}"), 200);
$admin->send('PUT', "/documents/{$open['id']}", ['accessLevel' => 'private']);
status('after changing it to private', $visitor->send('GET', "/public/documents/{$open['id']}"), 404);
status('invalid access level', $upload($admin, ['accessLevel' => 'everyone']), 422);

$ann = ['title' => 'Draftword', 'categoryId' => $annCat, 'priority' => 'normal', 'status' => 'draft', 'content' => 'x',
    'attachment' => ['name' => 'draftattach.pdf', 'data' => $pdf]];
[, $a] = $admin->send('POST', '/announcements', $ann);
$file = $a['attachment']['id'] ?? 0;
$listed = fn(): bool => in_array($file, ids($visitor->send('GET', '/public/documents')[1]), true)
    || str_contains(json_encode($visitor->send('GET', '/public/search?q=draftattach')[1]['documents']), 'draftattach');
status('draft attachment', $visitor->send('GET', "/public/documents/$file"), 404);
check('draft attachment is not listed or searchable', !$listed());
$put = fn(array $change) => $admin->send('PUT', "/announcements/{$a['id']}",
    $change + ['attachment' => ['id' => $file]] + $ann);
$put(['status' => 'published']);
status('published attachment', $visitor->send('GET', "/public/documents/$file"), 200);
$put(['status' => 'published', 'publishedAt' => date('Y-m-d', strtotime('+5 days'))]);
status('future announcement attachment', $visitor->send('GET', "/public/documents/$file"), 404);
$put(['status' => 'published', 'publishedAt' => '2020-01-01', 'expiresAt' => '2020-01-02']);
status('expired announcement attachment', $visitor->send('GET', "/public/documents/$file"), 404);
$put(['status' => 'published', 'attachment' => null]);
status('removed attachment', $visitor->send('GET', "/public/documents/$file"), 404);
check('removed attachment is not listed or searchable', !$listed());

echo "\n-- Authors --\n";
$news = ['title' => 'Adminnews', 'categoryId' => $newsCat, 'status' => 'published', 'content' => 'x'];
[, $theirs] = $admin->send('POST', '/news', $news);
[$s, $mine] = $author->send('POST', '/news', ['status' => 'draft', 'title' => 'Mine'] + $news);
check('author creates a news draft', $s === 201, $mine);
status('author edits own draft', $author->send('PUT', "/news/{$mine['id']}", ['status' => 'draft'] + $news), 200);
status('author publishes own draft', $author->send('PUT', "/news/{$mine['id']}", $news), 403);
status('author creates published news', $author->send('POST', '/news', $news), 403);
status("author edits admin's news", $author->send('PUT', "/news/{$theirs['id']}", ['status' => 'draft'] + $news), 403);
status("author deletes admin's news", $author->send('DELETE', "/news/{$theirs['id']}"), 403);
status('author publishes an announcement', $author->send('POST', '/announcements', ['status' => 'published'] + $ann), 403);
status("author deletes admin's announcement", $author->send('DELETE', "/announcements/{$a['id']}"), 403);
$event = ['title' => 'Ev', 'categoryId' => $eventCat, 'startDate' => '2030-01-01', 'state' => 'published'];
[, $ev] = $editor->send('POST', '/events', $event);
status('author publishes an event', $author->send('POST', '/events', $event), 403);
status("author deletes editor's event", $author->send('DELETE', "/events/{$ev['id']}"), 403);
status('author deletes own draft', $author->send('DELETE', "/news/{$mine['id']}"), 200);
status('author lists messages', $author->send('GET', '/messages'), 403);
status('author opens a message', $author->send('GET', '/messages/c-1'), 403);
status('author deletes a message', $author->send('DELETE', '/messages/c-1'), 403);
status('editor lists messages', $editor->send('GET', '/messages'), 200);
foreach (['news-categories', 'event-categories', 'announcement-categories', 'document-categories', 'campuses',
    'colleges', 'departments', 'programs', 'faculty'] as $area) {
    status("author adds to $area", $author->send('POST', "/$area", ['name' => 'N']), 403);
}
status('author changes homepage', $author->send('PUT', '/homepage/settings', ['settings' => ['welcome_heading' => 'x']]), 403);
status('author still reads categories', $author->send('GET', '/news-categories'), 200);
status('author uploads a public document', $upload($author, ['accessLevel' => 'public']), 403);
[$s, $own] = $upload($author, []);
check('author uploads a private document', $s === 201, $own);
status('author makes it public', $author->send('PUT', "/documents/{$own['id']}", ['accessLevel' => 'public']), 403);
status("author deletes admin's document", $author->send('DELETE', "/documents/{$open['id']}"), 403);
[, $pic] = $admin->send('POST', '/media', ['data' => $png]);
status("author deletes admin's image", $author->send('DELETE', "/media/{$pic['id']}"), 403);

echo "\n-- What the public sees --\n";
$person = ['firstName' => 'Hiddenperson', 'lastName' => 'Z', 'position' => 'P', 'status' => 'inactive', 'photoData' => $png];
[, $staff] = $admin->send('POST', '/faculty', $person);
check('inactive staff not in public list', !in_array($staff['id'], ids($visitor->send('GET', '/public/faculty')[1]), true));
check('inactive staff not listed with ?status=inactive',
    !in_array($staff['id'], ids($visitor->send('GET', '/public/faculty?status=inactive')[1]), true));
status('inactive staff by id', $visitor->send('GET', "/public/faculty/{$staff['id']}"), 404);
check('inactive staff not in search', $visitor->send('GET', '/public/search?q=Hiddenperson')[1]['faculty'] === []);
status('inactive staff photo', $visitor->send('GET', "/public/media/{$staff['photoMediaId']}"), 404);
status('staff can preview the photo', $admin->send('GET', "/media/{$staff['photoMediaId']}"), 200);
check('preview link is the signed-in one', str_ends_with($staff['photoUrl'], "/api/media/{$staff['photoMediaId']}"), $staff['photoUrl']);

$later = date('Y-m-d', strtotime('+5 days'));
[, $future] = $admin->send('POST', '/news', ['title' => 'Futureword', 'publishedAt' => $later, 'image' => $png] + $news);
$mediaId = (int) basename($future['image']);
check('future news not in public list', !in_array($future['id'], ids($visitor->send('GET', '/public/news')[1]), true));
check('future news not in search', $visitor->send('GET', '/public/search?q=Futureword')[1]['news'] === []);
status('future news cover', $visitor->send('GET', "/public/media/$mediaId"), 404);
check('hidden images not in public media list', array_intersect([$mediaId, $staff['photoMediaId']],
    ids($visitor->send('GET', '/public/media')[1])) === []);
$admin->send('PUT', '/homepage/featured', ['items' => [['content_type' => 'news', 'content_id' => $future['id']]]]);
check('future news not featured', $visitor->send('GET', '/homepage/public')[1]['data']['featured'] === []);
check('todays news still listed', in_array($theirs['id'], ids($visitor->send('GET', '/public/news')[1]), true));

$admin->send('PUT', "/faculty/{$staff['id']}", ['status' => 'active'] + array_diff_key($person, ['photoData' => 1]));
status('active staff photo', $visitor->send('GET', "/public/media/{$staff['photoMediaId']}"), 200);
check('active staff listed', in_array($staff['id'], ids($visitor->send('GET', '/public/faculty')[1]), true));

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
