<?php
/** Sends the site's front door, and links that still point here, to the public pages. */
declare(strict_types=1);

$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
// PHP's built-in server sends unknown addresses here too.
if ($path !== $base . '/' && $path !== $base . '/index.php') {
    http_response_code(404);
    exit('Page not found.');
}

$target = 'client-ui/home/home-screen.html';
if (isset($_GET['q']) && is_string($_GET['q'])) {
    $target = 'client-ui/search/search.html?q=' . rawurlencode($_GET['q']);
} elseif (isset($_GET['contact'])) {
    $target = 'client-ui/contact/contact.html';
}

header('Location: ' . $base . '/' . $target, true, 302);
