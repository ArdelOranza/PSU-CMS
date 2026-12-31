<?php
/**
 * Tests for plain-api: sign-in, roles and public visibility.
 *
 *   php tests/api_test.php
 *
 * Needs PHP 8.1+ (curl, pdo_mysql, mbstring, fileinfo, gd, zip) and a running MySQL/MariaDB.
 * Set PSU_TEST_DSN (without dbname), PSU_TEST_DB_USER and PSU_TEST_DB_PASS if the defaults
 * (127.0.0.1:3306, root, no password) are not yours.
 *
 * It drops and recreates the database `psu_cms_api_test`. The API runs from a temporary copy,
 * so your config.php, sessions and uploads are not touched.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const TEST_DB = 'psu_cms_api_test';
const PASSWORD = 'correct-horse-battery';

$root = dirname(__DIR__);
$dsn = getenv('PSU_TEST_DSN') ?: 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
$dbUser = getenv('PSU_TEST_DB_USER') ?: 'root';
$dbPass = getenv('PSU_TEST_DB_PASS') ?: '';
preg_match('/host=([^;]+)/', $dsn, $host);
preg_match('/port=(\d+)/', $dsn, $dbPort);

// ---- Database ------------------------------------------------------------

$pdo = new PDO($dsn, $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('DROP DATABASE IF EXISTS ' . TEST_DB);
$pdo->exec('CREATE DATABASE ' . TEST_DB);
$pdo->exec('USE ' . TEST_DB);
$sql = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents("$root/database/psu_cms_admin.sql"));
$import = $pdo->query($sql);
while ($import->nextRowset()) {
    // An error in any later statement is thrown here.
}
$import->closeCursor();

// ---- Temporary copy of the API and its server ----------------------------

function copyTree(string $from, string $to): void
{
    mkdir($to, 0775, true);
    foreach (array_diff(scandir($from), ['.', '..']) as $name) {
        is_dir("$from/$name") ? copyTree("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (array_diff(scandir($path), ['.', '..']) as $name) {
        is_dir("$path/$name") ? removeTree("$path/$name") : unlink("$path/$name");
    }
    rmdir($path);
}

$work = sys_get_temp_dir() . '/psu-api-test-' . bin2hex(random_bytes(6));
copyTree("$root/plain-api/public", "$work/plain-api/public");
copyTree("$root/plain-api/src", "$work/plain-api/src");
foreach (['sessions', 'throttle', 'uploads/public', 'uploads/private'] as $folder) {
    mkdir("$work/plain-api/storage/$folder", 0775, true);
}
copyTree("$root/uploads/docs", "$work/uploads/docs");
copyTree("$root/uploads/media", "$work/uploads/media");

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);

file_put_contents("$work/plain-api/config.php", '<?php return ' . var_export([
    'db_host' => $host[1] ?? '127.0.0.1', 'db_port' => (int) ($dbPort[1] ?? 3306),
    'db_name' => TEST_DB, 'db_user' => $dbUser, 'db_pass' => $dbPass,
    'secure_cookie' => false, 'allowed_origins' => ['http://localhost:8000'],
    'allowed_hosts' => ['CMS.example.test'],
    'trusted_proxies' => ['127.0.0.1'],
], true) . ';');

$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$work/plain-api/public", "$work/plain-api/public/index.php"],
    [1 => ['file', "$work/server.log", 'w'], 2 => ['file', "$work/server.log", 'a']],
    $pipes
);
register_shutdown_function(function () use ($server, $work) {
    proc_terminate($server);
    proc_close($server);
    removeTree($work);
});
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
    usleep(100000);
}
$base = "http://127.0.0.1:$port/api";

// ---- Helpers --------------------------------------------------------------

/** One browser: its own cookies and CSRF token. */
final class Client
{
    private CurlHandle $curl;
    public string $token = '';

    public function __construct(private string $base)
    {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '',
            CURLOPT_TIMEOUT => 15]);
    }

    /** Returns [status, decoded JSON or raw body]. */
    public function send(string $method, string $path, ?array $body = null, array $headers = []): array
    {
        $headers += ['Content-Type' => 'application/json', 'X-CSRF-TOKEN' => $this->token];
        curl_setopt_array($this->curl, [
            CURLOPT_URL => $this->base . $path,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body === null ? '' : json_encode($body),
            CURLOPT_HTTPHEADER => array_map(fn ($k, $v) => "$k: $v", array_keys($headers), $headers),
        ]);
        $raw = (string) curl_exec($this->curl);
        $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
        $data = json_decode($raw, true) ?? $raw;
        if (is_array($data) && isset($data['csrfToken'])) {
            $this->token = $data['csrfToken'];
        }
        return [$status, $data];
    }

    public function get(string $path): array
    {
        return $this->send('GET', $path);
    }

    public function signIn(string $email, string $password = PASSWORD): int
    {
        $this->get('/auth/csrf');
        return $this->send('POST', '/auth/login', compact('email', 'password'))[0];
    }
}

$failed = 0;
$passed = 0;
$known = 0;

function check(string $name, bool $ok): void
{
    global $failed, $passed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $name . "\n";
}

/** A problem from the backend evaluation that is not fixed yet. It does not fail the run. */
function knownProblem(int $number, string $name, bool $stillHappens): void
{
    global $known;
    $known += (int) $stillHappens;
    echo ($stillHappens ? "  KNOWN problem $number: " : "  FIXED? problem $number (make this a check): ") . "$name\n";
}

function ids(mixed $rows): array
{
    return is_array($rows) ? array_column($rows, 'id') : [];
}

// ---- Sign-in ---------------------------------------------------------------

echo "Sign-in and request protection\n";
$anon = new Client($base);
$admin = new Client($base);

check('sample accounts are inactive with no usable password',
    (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active' OR password_hash <> '!'")->fetchColumn() === 0);
check('a new database asks for first-time setup', $anon->get('/auth/setup/status')[1]['setupRequired'] ?? false);
check('a sample account cannot sign in', $anon->signIn('maria.santos@university.edu') === 422);

$admin->get('/auth/csrf');
$details = ['fullName' => 'Test Admin', 'email' => 'admin@example.com', 'password' => PASSWORD];
check('setup refuses a short password',
    $admin->send('POST', '/auth/setup', ['password' => 'short'] + $details)[0] === 422);
check('setup needs a CSRF token',
    $admin->send('POST', '/auth/setup', $details, ['X-CSRF-TOKEN' => 'wrong'])[0] === 419);
// Its own session: cookies belong to the address they were issued on.
$outside = new Client($base);
$site = ['Host' => 'cms.example.test'];
$outside->send('GET', '/auth/csrf', null, $site);
check('setup is refused on a real web address',
    $outside->send('POST', '/auth/setup', $details, $site)[0] === 403);
check('setup is refused when a proxy passed the request on',
    $admin->send('POST', '/auth/setup', $details, ['X-Forwarded-For' => '203.0.113.5'])[0] === 403);
check('setup creates the first administrator', $admin->send('POST', '/auth/setup', $details)[0] === 201);
check('setup cannot be run twice', $admin->send('POST', '/auth/setup', $details)[0] === 409);
check('the administrator is signed in', ($admin->get('/auth/me')[1]['user']['role'] ?? '') === 'admin');

$again = new Client($base);
check('a wrong password is refused', $again->signIn('admin@example.com', 'not-the-password') === 422);
check('the right password signs in', $again->signIn('admin@example.com') === 200);
$again->send('POST', '/auth/logout', []);
check('signing out ends the session', $again->get('/auth/me')[0] === 401);
check('an untrusted Host header is refused',
    $anon->send('GET', '/public/news', null, ['Host' => 'evil.example'])[0] === 400);

// ---- Roles -----------------------------------------------------------------

echo "Roles\n";
$roles = $pdo->query('SELECT name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$users = [];
foreach (['editor' => 'Editor', 'author' => 'Author'] as $key => $roleName) {
    [$status, $record] = $admin->send('POST', '/users', ['fullName' => "Test $roleName",
        'email' => "$key@example.com", 'roleId' => (int) $roles[$roleName], 'status' => 'active',
        'password' => PASSWORD]);
    check("administrator can create an $key account", $status === 201);
    $users[$key] = new Client($base);
    check("$key can sign in", $users[$key]->signIn("$key@example.com") === 200);
}
['editor' => $editor, 'author' => $author] = $users;

foreach (['/news', '/announcements', '/events', '/documents', '/users', '/site-settings', '/dashboard',
          '/messages', '/homepage'] as $path) {
    check("GET $path needs sign-in", $anon->get($path)[0] === 401);
}
foreach (['/users', '/user-roles', '/site-settings', '/navigation'] as $path) {
    check("GET $path is for administrators only",
        $admin->get($path)[0] === 200 && $editor->get($path)[0] === 403 && $author->get($path)[0] === 403);
}
check('an author cannot create users', $author->send('POST', '/users', [])[0] === 403);
check('changes need a CSRF token',
    $editor->send('POST', '/news', [], ['X-CSRF-TOKEN' => 'wrong'])[0] === 419);

// ---- Public visibility -----------------------------------------------------

echo "Public visibility\n";
$today = date('Y-m-d');
$future = date('Y-m-d', strtotime('+30 days'));
$past = date('Y-m-d', strtotime('-30 days'));

function create(Client $client, string $path, array $data): int
{
    [$status, $record] = $client->send('POST', $path, $data);
    if ($status !== 201) {
        throw new RuntimeException("POST $path returned $status: " . json_encode($record));
    }
    return (int) $record['id'];
}

$news = fn (string $title, string $status, ?string $date = null) => ['title' => $title, 'categoryId' => 1,
    'status' => $status, 'content' => '<p>Text</p>', 'publishedAt' => $date];
$published = create($editor, '/news', $news('Published ₱ news', 'published'));
$draft = create($editor, '/news', $news('Draft news', 'draft'));
$list = $anon->get('/public/news')[1];
check('published news is public', in_array($published, ids($list)));
check('draft news is hidden', !in_array($draft, ids($list)));
check('draft news is not found by search',
    !in_array($draft, ids($anon->get('/public/search?q=Draft')[1]['news'] ?? [])));
$later = create($editor, '/news', $news('Future news', 'published', $future));
check('news dated in the future is hidden', !in_array($later, ids($anon->get('/public/news')[1])));
check('future news is not found by search',
    !in_array($later, ids($anon->get('/public/search?q=Future')[1]['news'] ?? [])));
$today_news = create($editor, '/news', $news('Today news', 'published', $today));
check('news dated today is public', in_array($today_news, ids($anon->get('/public/news')[1])));

$notice = fn (string $title, string $status, ?string $from, ?string $to) => ['title' => $title,
    'categoryId' => 1, 'priority' => 'normal', 'status' => $status, 'content' => 'Text',
    'publishedAt' => $from, 'expiresAt' => $to];
$current = create($editor, '/announcements', $notice('Current', 'published', $today, $future));
$hidden = [
    'a draft' => create($editor, '/announcements', $notice('Draft', 'draft', $today, $future)),
    'an expired' => create($editor, '/announcements', $notice('Expired', 'published', $past, $past)),
    'a future' => create($editor, '/announcements', $notice('Later', 'published', $future, null)),
];
$list = ids($anon->get('/public/announcements')[1]);
check('a current announcement is public', in_array($current, $list));
foreach ($hidden as $kind => $id) {
    check("$kind announcement is hidden", !in_array($id, $list));
}

$event = fn (string $title, string $state) => ['title' => $title, 'categoryId' => 1, 'startDate' => $future,
    'state' => $state];
$open = create($editor, '/events', $event('Open day', 'published'));
$planned = create($editor, '/events', $event('Planned', 'draft'));
$list = ids($anon->get('/public/events')[1]);
check('a published event is public', in_array($open, $list));
check('a draft event is hidden', !in_array($planned, $list));

$feature = ['items' => [['content_type' => 'news', 'content_id' => $published, 'is_active' => true]]];
check('published news can be featured', $editor->send('PUT', '/homepage/featured', $feature)[0] === 200);
$editor->send('PUT', "/news/$published", $news('Withdrawn headline', 'draft'));
check('a withdrawn featured item is not sent to the public',
    !str_contains(json_encode($anon->get('/homepage/public')[1]), 'Withdrawn headline'));
check('the CMS still lists the withdrawn featured item',
    str_contains(json_encode($editor->get('/homepage/featured')[1]), 'Withdrawn headline'));

$person = fn (string $first, string $status) => ['firstName' => $first, 'lastName' => 'Person',
    'position' => 'Instructor', 'status' => $status];
[$glanceCode, $before] = $anon->get('/public/glance');
check('anyone can read the glance counts', $glanceCode === 200
    && array_keys($before) === ['campuses', 'colleges', 'departments', 'programs', 'faculty']);
$activeStaff = create($editor, '/faculty', $person('Activename', 'active'));
$formerStaff = create($editor, '/faculty', $person('Formername', 'inactive'));
$list = ids($anon->get('/public/faculty?status=inactive')[1]);
check('only active staff are listed publicly', in_array($activeStaff, $list) && !in_array($formerStaff, $list));
check('an inactive profile is not public', $anon->get("/public/faculty/$formerStaff")[0] === 404);
check('inactive staff are not found by search',
    !in_array($formerStaff, ids($anon->get('/public/search?q=Formername')[1]['faculty'] ?? [])));
check('the CMS still lists inactive staff', in_array($formerStaff, ids($editor->get('/faculty')[1])));
check('the glance counts only active staff', $anon->get('/public/glance')[1]['faculty'] === $before['faculty'] + 1);

// ---- Long lists ------------------------------------------------------------

echo "Long lists\n";
$insert = $pdo->prepare("INSERT INTO events (title, category_id, campus_id, start_at, status, slug, created_by,
    created_at, updated_at) SELECT ?, 1, campus_id, ?, 'published', ?, created_by, NOW(), NOW()
    FROM events WHERE event_id = $open");
for ($i = 0; $i < 210; $i++) {
    $insert->execute(["Bulk $i", '2020-01-01 08:00:00', "bulk-$i"]);
}
$newest = create($editor, '/events', ['title' => 'Newest event', 'categoryId' => 1,
    'startDate' => date('Y-m-d', strtotime('+90 days')), 'state' => 'published']);
foreach (['/public/events' => $anon, '/events' => $editor] as $path => $who) {
    $all = [];
    for ($page = 1; $page <= 4; $page++) {
        $rows = $who->get("$path?page=$page")[1];
        check("$path page $page holds at most 100", count($rows) <= 100);
        $all = array_merge($all, ids($rows));
    }
    check("$path reaches past 200 records without repeats",
        in_array($newest, $all) && count($all) > 200 && count($all) === count(array_unique($all)));
}
check('search finds an event beyond the first 100',
    in_array($newest, ids($anon->get('/public/search?q=Newest')[1]['events'] ?? [])));

// ---- Files -----------------------------------------------------------------

echo "Files\n";
foreach (['/public/documents/1', '/public/documents/2', '/public/media/1', '/public/media/2'] as $path) {
    check("sample file $path downloads", $anon->get($path)[0] === 200);
}
$upload = create($editor, '/documents', ['title' => 'Staff memo', 'fileName' => 'memo.txt',
    'data' => 'data:text/plain;base64,' . base64_encode('Internal only')]);
check('a new upload is private by default', $anon->get("/public/documents/$upload")[0] === 404);
$editor->send('PUT', "/documents/$upload", ['accessLevel' => 'public']);
check('an editor can make a document public', $anon->get("/public/documents/$upload")[0] === 200);
$editor->send('PUT', "/documents/$upload", ['accessLevel' => 'private']);
check('a private document is not public', $anon->get("/public/documents/$upload")[0] === 404);
check('a private document needs sign-in', $anon->get("/staff/documents/$upload")[0] === 401);
check('signed-in staff can open a private document', $author->get("/staff/documents/$upload")[0] === 200);

$attached = $notice('With file', 'draft', $today, $future)
    + ['attachment' => ['name' => 'plan.txt', 'data' => 'data:text/plain;base64,' . base64_encode('Plan')]];
[, $record] = $editor->send('POST', '/announcements', $attached);
$noticeId = $record['id'];
$file = $record['attachment']['id'];
$attached['attachment'] = ['id' => $file];
$listed = fn () => in_array($file, ids($anon->get('/public/documents')[1]));
check('a draft attachment is hidden', !$listed() && $anon->get("/public/documents/$file")[0] === 404);
$editor->send('PUT', "/documents/$file", ['accessLevel' => 'public']);
check('marking it public does not expose a draft attachment', $anon->get("/public/documents/$file")[0] === 404);
$editor->send('PUT', "/documents/$file", ['accessLevel' => 'private']);
$editor->send('PUT', "/announcements/$noticeId", ['status' => 'published'] + $attached);
check('a published attachment is public', $listed() && $anon->get("/public/documents/$file")[0] === 200);
$editor->send('PUT', "/announcements/$noticeId", ['status' => 'archived'] + $attached);
check('an archived attachment is hidden again', !$listed() && $anon->get("/public/documents/$file")[0] === 404);

// ---- Draft images and removed attachments -----------------------------------

echo "Draft images and removed attachments\n";
ob_start();
imagepng(imagecreatetruecolor(2, 2));
$png = 'data:image/png;base64,' . base64_encode(ob_get_clean());
$listedImage = fn (int $id) => in_array($id, ids($anon->get('/public/media')[1]));

[, $story] = $editor->send('POST', '/news', $news('Story with cover', 'draft') + ['image' => $png]);
$cover = (int) basename($story['image']);
check('a draft cover uses the signed-in address', str_ends_with($story['image'], "/api/media/$cover"));
check('a draft cover is not public', $anon->get("/public/media/$cover")[0] === 404 && !$listedImage($cover));
check('staff can preview a draft cover', $author->get("/media/$cover")[0] === 200);
check('the preview needs sign-in', $anon->get("/media/$cover")[0] === 401);
[, $story] = $editor->send('PUT', "/news/{$story['id']}", $news('Story with cover', 'published'));
check('a published cover is public', str_ends_with($story['image'], "/api/public/media/$cover")
    && $anon->get("/public/media/$cover")[0] === 200 && $listedImage($cover));
$editor->send('PUT', "/news/{$story['id']}", $news('Story with cover', 'draft'));
check('a withdrawn cover is hidden again', $anon->get("/public/media/$cover")[0] === 404 && !$listedImage($cover));

$photo = create($editor, '/media', ['data' => $png, 'title' => 'Portrait']);
check('a new library image is private', $anon->get("/public/media/$photo")[0] === 404 && !$listedImage($photo));
create($editor, '/faculty', $person('Photographed', 'active') + ['photoMediaId' => $photo]);
check('a photo of active staff is public', $anon->get("/public/media/$photo")[0] === 200 && $listedImage($photo));

$withFile = $notice('Removable file', 'draft', $today, $future)
    + ['attachment' => ['name' => 'secret.txt', 'data' => 'data:text/plain;base64,' . base64_encode('Secret')]];
[, $record] = $editor->send('POST', '/announcements', $withFile);
$removed = $record['attachment']['id'];
$editor->send('PUT', "/announcements/{$record['id']}", ['attachment' => null] + $withFile);
check('a removed draft attachment is not named publicly',
    !in_array($removed, ids($anon->get('/public/documents')[1])));
check('staff still see the removed file', in_array($removed, ids($editor->get('/documents')[1])));

$live = $notice('Live file', 'published', $today, $future)
    + ['attachment' => ['name' => 'live.txt', 'data' => 'data:text/plain;base64,' . base64_encode('Live')]];
[, $record] = $editor->send('POST', '/announcements', $live);
$liveId = $record['attachment']['id'];
$liveDoc = array_column($editor->get('/documents')[1], null, 'id')[$liveId] ?? [];
check('the CMS is told a published attachment is public', ($liveDoc['publicAsAttachment'] ?? false) === true);

// ---- Banner images ---------------------------------------------------------

echo "Banner images\n";
[, $banner] = $editor->send('POST', '/homepage/banners', ['title' => 'Hidden', 'image' => $png, 'is_active' => false]);
$bannerId = $banner['data']['banner_id'];
check('an inactive banner uses the signed-in address',
    str_ends_with($banner['data']['image_url'], "/homepage/banners/$bannerId/preview"));
check('an inactive banner image is not public', $anon->get("/homepage/banners/$bannerId/image")[0] === 404);
check('staff can preview an inactive banner', $editor->get("/homepage/banners/$bannerId/preview")[0] === 200);
check('the banner preview needs sign-in', $anon->get("/homepage/banners/$bannerId/preview")[0] === 401);
$editor->send('PUT', "/homepage/banners/$bannerId", ['is_active' => true]);
check('an active banner image is public', $anon->get("/homepage/banners/$bannerId/image")[0] === 200);

// ---- Author limits and account changes --------------------------------------

echo "Author limits and accounts\n";
check("an author cannot delete an editor's news", $author->send('DELETE', "/news/$draft")[0] === 403);
check("an author cannot edit an editor's news",
    $author->send('PUT', "/news/$draft", $news('Taken over', 'draft'))[0] === 403);
check('an author cannot publish', $author->send('POST', '/news', $news('Rush', 'published'))[0] === 403);
$own = create($author, '/news', $news('My draft', 'draft'));
check('an author can edit an own draft',
    $author->send('PUT', "/news/$own", $news('My better draft', 'draft'))[0] === 200);
check('an author cannot publish an own draft',
    $author->send('PUT', "/news/$own", $news('My draft', 'published'))[0] === 403);
$editor->send('PUT', "/news/$own", $news('My draft', 'published'));
check('an author cannot change it once published', $author->send('DELETE', "/news/$own")[0] === 403);
$ownEvent = create($author, '/events', $event('My event', 'draft'));
check('an author can delete an own draft', $author->send('DELETE', "/events/$ownEvent")[0] === 200);
check("an author cannot delete an editor's announcement",
    $author->send('DELETE', "/announcements/$current")[0] === 403);
check("an author cannot delete an editor's document", $author->send('DELETE', "/documents/$upload")[0] === 403);
check('an author cannot upload a public document', $author->send('POST', '/documents', ['title' => 'x',
    'fileName' => 'x.txt', 'data' => 'data:text/plain;base64,eA==', 'accessLevel' => 'public'])[0] === 403);
check('an author cannot read messages', $author->get('/messages')[0] === 403);
foreach (['/campuses', '/colleges', '/departments', '/programs', '/faculty', '/homepage/banners'] as $path) {
    check("an author cannot add to $path", $author->send('POST', $path, [])[0] === 403);
}

$editorId = (int) $pdo->query("SELECT user_id FROM users WHERE email = 'editor@example.com'")->fetchColumn();
$admin->send('PUT', "/users/$editorId", ['fullName' => 'Test Editor', 'email' => 'editor@example.com',
    'roleId' => (int) $roles['Editor'], 'status' => 'inactive']);
check('a deactivated account loses its session', $editor->get('/auth/me')[0] === 401);
check('a deactivated account cannot sign in', (new Client($base))->signIn('editor@example.com') === 422);

$guess = new Client($base);
for ($i = 0; $i < 5; $i++) {
    $guess->signIn('author@example.com', 'wrong-password-' . $i);
}
check('five failed sign-ins block the account for a while', $guess->signIn('author@example.com') === 422);

echo "\nWeb address\n";
$visitor = new Client($base);
$as = fn (string $host) => $visitor->send('GET', '/public/options', null, ['Host' => $host])[0];
check('a configured web address is accepted', $as('cms.example.test') === 200);
check('a configured web address with a port is accepted', $as('cms.example.test:443') === 200);
check('localhost still works beside a configured address', $as('localhost') === 200);
check('an unknown web address is refused', $as('other.example.test') === 400);
check('a look-alike web address is refused', $as('cms.example.test.other.test') === 400);

echo "\nRemote connections\n";
require "$root/plain-api/src/security.php";
$remote = ['REMOTE_ADDR' => '203.0.113.5', 'HTTP_HOST' => 'cms.example.test'];
check('a remote visitor is refused over plain HTTP', !connectionAllowed($remote, true));
check('a remote visitor is refused without a secure cookie', !connectionAllowed($remote + ['HTTPS' => 'on'], false));
check('a remote visitor is allowed over HTTPS', connectionAllowed($remote + ['HTTPS' => 'on'], true));
check('a claimed HTTPS header is not trusted',
    !connectionAllowed($remote + ['HTTP_X_FORWARDED_PROTO' => 'https'], true));
check('this computer is still allowed', connectionAllowed(['REMOTE_ADDR' => '::1'], false));
check('a remote visitor cannot run setup over HTTPS',
    !setupAllowed(['HTTPS' => 'on', 'HTTP_HOST' => 'localhost'] + $remote));

echo "\nAttachment size\n";
$sized = fn (int $bytes) => ['title' => "Size $bytes", 'fileName' => "size-$bytes.txt",
    'data' => 'data:text/plain;base64,' . base64_encode(str_repeat('a', $bytes))];
$bigAdmin = new Client($base);
$bigAdmin->get('/auth/csrf');
$bigAdmin->signIn('admin@example.com');
$bigAdmin->get('/auth/csrf');
check('a 5 MB document is accepted', $bigAdmin->send('POST', '/documents', $sized(5 * 1024 * 1024))[0] === 201);
check('a document one byte over 5 MB is refused',
    $bigAdmin->send('POST', '/documents', $sized(5 * 1024 * 1024 + 1))[0] === 422);

$big = $notice('Big attachment', 'draft', $today, $future) + ['attachment' => [
    'name' => 'big.txt', 'data' => 'data:text/plain;base64,' . base64_encode(str_repeat('b', 5 * 1024 * 1024))]];
[$code, $made] = $bigAdmin->send('POST', '/announcements', $big);
check('an announcement takes a 5 MB attachment', $code === 201 && !empty($made['attachment']['id']), "got $code " . json_encode($made['errors'] ?? $made['message'] ?? null));

echo "\nProxies\n";
$proxies = ['127.0.0.1'];
$via = fn (string $for, string $proto = 'https') => ['REMOTE_ADDR' => '127.0.0.1',
    'HTTP_X_FORWARDED_FOR' => $for, 'HTTP_X_FORWARDED_PROTO' => $proto];
check('a trusted proxy gives the visitor address', clientAddress($via('203.0.113.5'), $proxies) === '203.0.113.5');
check('a made-up address before the real one is ignored',
    clientAddress($via('127.0.0.1, 203.0.113.5'), $proxies) === '203.0.113.5');
check('an unreadable address is not treated as local', !fromThisComputer($via('unknown'), $proxies));
check('a proxy that sends only the protocol is not treated as local', !fromThisComputer(
    ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'http'], $proxies));
check('an unlisted proxy is not treated as local', !fromThisComputer($via('203.0.113.5'), []));
check('forwarding headers from a stranger are ignored',
    clientAddress(['REMOTE_ADDR' => '198.51.100.9'] + $via('127.0.0.1'), $proxies) === '198.51.100.9');
check('a proxied visitor is allowed over HTTPS', connectionAllowed($via('203.0.113.5'), true, $proxies));
check('a proxied visitor is refused over plain HTTP',
    !connectionAllowed($via('203.0.113.5', 'http'), true, $proxies));
check('a direct request from the proxy machine is still local', fromThisComputer(['REMOTE_ADDR' => '127.0.0.1'], $proxies));
check('the running API refuses a proxied visitor over plain HTTP', $visitor->send('GET', '/auth/csrf', null,
    ['X-Forwarded-For' => '203.0.113.5', 'X-Forwarded-Proto' => 'http'])[0] === 403);

echo "\nAttempt limits\n";
$sprayer = new Client($base);
$sprayer->get('/auth/csrf');
for ($i = 0; $i < 20; $i++) {
    if ($i === 10) {
        $sprayer->signIn('admin@example.com');
        $sprayer->get('/auth/csrf');
    }
    $sprayer->signIn("nobody$i@example.com", 'wrong-password');
}
check('a successful sign-in does not reset the limit for an address', $sprayer->signIn('admin@example.com') === 422);

echo "\n$passed passed, $failed failed, $known known problems still open\n";
if ($failed) {
    echo "--- server log ---\n" . implode('', array_slice(file("$work/server.log"), -20));
}
exit($failed ? 1 : 0);
