<?php
declare(strict_types=1);

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/security.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/dashboard.php';
require __DIR__ . '/../src/messages.php';
require __DIR__ . '/../src/files.php';
require __DIR__ . '/../src/content.php';
require __DIR__ . '/../src/public.php';
require __DIR__ . '/../src/homepage.php';
require __DIR__ . '/../src/categories.php';
require __DIR__ . '/../src/editor.php';
require __DIR__ . '/../src/academics.php';
require __DIR__ . '/../src/news.php';
require __DIR__ . '/../src/events.php';
require __DIR__ . '/../src/library.php';
require __DIR__ . '/../src/people.php';
require __DIR__ . '/../src/navigation.php';
require __DIR__ . '/../src/sections.php';

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Manila');
securityHeaders();

const OPEN = 'open';

// [method, path pattern, handler, needs sign-in, allowed roles (optional)]
// "needs sign-in" can also be OPEN: a public page, with no session and no connection check.
$routes = [
    ['GET',  '/api/auth/csrf',                      'csrfToken',            false],
    ['GET',  '/api/auth/setup/status',              'setupStatus',          false],
    ['POST', '/api/auth/setup',                     'setupInitial',         false],
    ['POST', '/api/auth/login',                     'login',                false],
    ['GET',  '/api/auth/me',                        'meRoute',              true],
    ['GET',  '/api/auth/notifications',             'notifications',        true],
    ['PUT',  '/api/auth/notifications/(\d+)/read',  'markNotificationRead', true],
    ['PUT',  '/api/auth/account',                   'updateAccount',        true],
    ['PUT',  '/api/auth/password',                  'changePassword',       true],
    ['POST', '/api/auth/logout',                    'logout',               true],
    ['GET',  '/api/site-settings',                  'showSettings',         true, ['admin']],
    ['PUT',  '/api/site-settings',                  'updateSettings',       true, ['admin']],
    ['GET',  '/api/dashboard',                      'showDashboard',        true, ['admin', 'editor', 'author']],
    ['GET',  '/api/contact/options',                   'contactOptions',     false],
    ['POST', '/api/contact-submissions',               'submitContact',      false],
    ['GET',  '/api/messages',                          'listMessages',       true, ['admin', 'editor']],
    ['GET',  '/api/messages/([cf]-[0-9]+)',            'showMessage',        true, ['admin', 'editor']],
    ['PUT',  '/api/messages/([cf]-[0-9]+)',            'updateMessage',      true, ['admin', 'editor']],
    ['DELETE','/api/messages/([cf]-[0-9]+)',            'deleteMessage',      true, ['admin', 'editor']],
    ['GET',  '/api/public/options',                    'publicOptions',      OPEN],
    ['GET',  '/api/public/glance',                     'publicGlance',       OPEN],
    ['GET',  '/api/public/news',                       'publicNews',         OPEN],
    ['GET',  '/api/public/announcements',              'publicAnnouncements',OPEN],
    ['GET',  '/api/public/events',                     'publicEvents',       OPEN],
    ['GET',  '/api/public/faculty',                    'publicFaculty',      OPEN],
    ['GET',  '/api/public/faculty/(\d+)',              'publicFacultyShow',  OPEN],
    ['GET',  '/api/public/documents',                  'publicDocuments',    OPEN],
    ['GET',  '/api/public/media',                      'publicMediaList',    OPEN],
    ['GET',  '/api/public/search',                     'publicSearch',       OPEN],
    ['GET',  '/api/public/media/(\d+)',                'publicMedia',        OPEN],
    ['GET',  '/api/public/documents/(\d+)',            'publicDocument',     OPEN],
    ['GET',  '/api/staff/documents/(\d+)',           'staffDocument',       true],
    ['GET',  '/api/documents/(\d+)',                 'cmsDocument',         true, ['admin', 'editor', 'author']],
    ['GET',  '/api/media/(\d+)',                     'cmsMedia',            true, ['admin', 'editor', 'author']],
    ['GET',  '/api/homepage/public',                   'publicHomepage',     OPEN],
    ['GET',  '/api/homepage/banners/(\\d+)/image',     'bannerImage',        OPEN],
    ['GET',  '/api/homepage',                          'homepageIndex',      true, ['admin', 'editor', 'author']],
    ['GET',  '/api/homepage/settings',                 'getHomepageSettings',true, ['admin', 'editor', 'author']],
    ['PUT',  '/api/homepage/settings',                 'saveHomepageSettings',true, ['admin', 'editor']],
    ['GET',  '/api/homepage/banners/(\\d+)/preview',   'cmsBannerImage',     true, ['admin', 'editor', 'author']],
    ['GET',  '/api/homepage/banners',                  'getBanners',         true, ['admin', 'editor', 'author']],
    ['POST', '/api/homepage/banners',                  'addBanner',          true, ['admin', 'editor']],
    ['PUT',  '/api/homepage/banners/(\\d+)',           'updateBanner',       true, ['admin', 'editor']],
    ['DELETE','/api/homepage/banners/(\\d+)',           'deleteBanner',       true, ['admin', 'editor']],
    ['GET',  '/api/homepage/content/([a-z]+)',         'contentOptions',     true, ['admin', 'editor', 'author']],
    ['GET',  '/api/homepage/featured',                 'getFeatured',        true, ['admin', 'editor', 'author']],
    ['PUT',  '/api/homepage/featured',                 'saveFeatured',       true, ['admin', 'editor']],
    ['GET',  '/api/health',                            'cmsHealth',                  true, ['admin', 'editor', 'author']],
    ['GET',  '/api/options',                           'cmsOptions',                 true, ['admin', 'editor', 'author']],
    ['GET',  '/api/news-categories',                   'newsCategories',             true, ['admin', 'editor', 'author']],
    ['POST', '/api/news-categories',                   'addNewsCategory',            true, ['admin', 'editor']],
    ['PUT',  '/api/news-categories/(\\d+)',            'updateNewsCategory',         true, ['admin', 'editor']],
    ['DELETE','/api/news-categories/(\\d+)',            'deleteNewsCategory',         true, ['admin', 'editor']],
    ['GET',  '/api/announcement-categories',           'announcementCategories',     true, ['admin', 'editor', 'author']],
    ['POST', '/api/announcement-categories',           'addAnnouncementCategory',    true, ['admin', 'editor']],
    ['PUT',  '/api/announcement-categories/(\\d+)',    'updateAnnouncementCategory', true, ['admin', 'editor']],
    ['DELETE','/api/announcement-categories/(\\d+)',    'deleteAnnouncementCategory', true, ['admin', 'editor']],
    ['GET',  '/api/event-categories',                  'eventCategories',            true, ['admin', 'editor', 'author']],
    ['POST', '/api/event-categories',                  'addEventCategory',           true, ['admin', 'editor']],
    ['PUT',  '/api/event-categories/(\\d+)',           'updateEventCategory',        true, ['admin', 'editor']],
    ['DELETE','/api/event-categories/(\\d+)',           'deleteEventCategory',        true, ['admin', 'editor']],
    ['GET',  '/api/document-categories',               'documentCategories',         true, ['admin', 'editor', 'author']],
    ['POST', '/api/document-categories',               'addDocumentCategory',        true, ['admin', 'editor']],
    ['PUT',  '/api/document-categories/(\\d+)',        'updateDocumentCategory',     true, ['admin', 'editor']],
    ['DELETE','/api/document-categories/(\\d+)',        'deleteDocumentCategory',     true, ['admin', 'editor']],
    ['GET',  '/api/campuses',                          'campuses',                   true, ['admin', 'editor', 'author']],
    ['POST', '/api/campuses',                          'addCampus',                  true, ['admin', 'editor']],
    ['PUT',  '/api/campuses/(\\d+)',                   'updateCampus',               true, ['admin', 'editor']],
    ['DELETE','/api/campuses/(\\d+)',                   'deleteCampus',               true, ['admin', 'editor']],
    ['GET',  '/api/colleges',                          'colleges',                   true, ['admin', 'editor', 'author']],
    ['POST', '/api/colleges',                          'addCollege',                 true, ['admin', 'editor']],
    ['GET',  '/api/colleges/(\\d+)',                   'showCollege',                true, ['admin', 'editor', 'author']],
    ['PUT',  '/api/colleges/(\\d+)',                   'updateCollege',              true, ['admin', 'editor']],
    ['DELETE','/api/colleges/(\\d+)',                   'deleteCollege',              true, ['admin', 'editor']],
    ['GET',  '/api/departments',                       'departments',                true, ['admin', 'editor', 'author']],
    ['POST', '/api/departments',                       'addDepartment',              true, ['admin', 'editor']],
    ['GET',  '/api/departments/(\\d+)',                'showDepartment',             true, ['admin', 'editor', 'author']],
    ['PUT',  '/api/departments/(\\d+)',                'updateDepartment',           true, ['admin', 'editor']],
    ['DELETE','/api/departments/(\\d+)',                'deleteDepartment',           true, ['admin', 'editor']],
    ['GET',  '/api/programs',                          'programs',                   true, ['admin', 'editor', 'author']],
    ['POST', '/api/programs',                          'addProgram',                 true, ['admin', 'editor']],
    ['GET',  '/api/programs/(\\d+)',                   'showProgram',                true, ['admin', 'editor', 'author']],
    ['PUT',  '/api/programs/(\\d+)',                   'updateProgram',              true, ['admin', 'editor']],
    ['DELETE','/api/programs/(\\d+)',                   'deleteProgram',              true, ['admin', 'editor']],
    ['GET',    '/api/news',                        'listNews',                  true, ['admin', 'editor', 'author']],
    ['POST',   '/api/news',                        'addNews',                   true, ['admin', 'editor', 'author']],
    ['GET',    '/api/news/(\\d+)',                 'showNews',                  true, ['admin', 'editor', 'author']],
    ['PUT',    '/api/news/(\\d+)',                 'updateNews',                true, ['admin', 'editor', 'author']],
    ['DELETE', '/api/news/(\\d+)',                 'deleteNews',                true, ['admin', 'editor', 'author']],
    ['GET',    '/api/announcements',               'listAnnouncements',         true, ['admin', 'editor', 'author']],
    ['POST',   '/api/announcements',               'addAnnouncement',           true, ['admin', 'editor', 'author']],
    ['GET',    '/api/announcements/(\\d+)',        'showAnnouncement',          true, ['admin', 'editor', 'author']],
    ['PUT',    '/api/announcements/(\\d+)',        'updateAnnouncement',        true, ['admin', 'editor', 'author']],
    ['DELETE', '/api/announcements/(\\d+)',        'deleteAnnouncement',        true, ['admin', 'editor', 'author']],
    ['GET',    '/api/events',                      'listEvents',                true, ['admin', 'editor', 'author']],
    ['POST',   '/api/events',                      'addEvent',                  true, ['admin', 'editor', 'author']],
    ['GET',    '/api/events/(\\d+)',               'showEvent',                 true, ['admin', 'editor', 'author']],
    ['PUT',    '/api/events/(\\d+)',               'updateEvent',               true, ['admin', 'editor', 'author']],
    ['DELETE', '/api/events/(\\d+)',               'deleteEvent',               true, ['admin', 'editor', 'author']],
    ['GET',    '/api/media',                       'cmsMediaList',              true, ['admin', 'editor', 'author']],
    ['POST',   '/api/media',                       'addMedia',                  true, ['admin', 'editor', 'author']],
    ['GET',    '/api/media/(\\d+)/metadata',       'mediaMetadata',             true, ['admin', 'editor', 'author']],
    ['PUT',    '/api/media/(\\d+)',                'updateMedia',               true, ['admin', 'editor', 'author']],
    ['DELETE', '/api/media/(\\d+)',                'deleteMedia',               true, ['admin', 'editor', 'author']],
    ['GET',    '/api/documents',                   'cmsDocumentList',           true, ['admin', 'editor', 'author']],
    ['POST',   '/api/documents',                   'addDocument',               true, ['admin', 'editor', 'author']],
    ['PUT',    '/api/documents/(\\d+)',            'updateDocument',            true, ['admin', 'editor', 'author']],
    ['DELETE', '/api/documents/(\\d+)',            'deleteDocument',            true, ['admin', 'editor', 'author']],
    ['GET',    '/api/faculty',                     'listFaculty',               true, ['admin', 'editor', 'author']],
    ['POST',   '/api/faculty',                     'addFaculty',                true, ['admin', 'editor']],
    ['GET',    '/api/faculty/(\\d+)',              'showFaculty',               true, ['admin', 'editor', 'author']],
    ['PUT',    '/api/faculty/(\\d+)',              'updateFaculty',             true, ['admin', 'editor']],
    ['DELETE', '/api/faculty/(\\d+)',              'deleteFaculty',             true, ['admin', 'editor']],
    ['GET',    '/api/users',                       'listUsers',                 true, ['admin']],
    ['POST',   '/api/users',                       'addUser',                   true, ['admin']],
    ['GET',    '/api/users/(\\d+)',                'showUser',                  true, ['admin']],
    ['PUT',    '/api/users/(\\d+)',                'updateUser',                true, ['admin']],
    ['DELETE', '/api/users/(\\d+)',                'deleteUser',                true, ['admin']],
    ['GET',    '/api/user-roles',                  'listUserRoles',             true, ['admin']],
    ['PUT',    '/api/user-roles',                  'renameUserRole',            true, ['admin']],
    ['GET',    '/api/documents/(\\d+)/metadata',   'documentMetadata',        true, ['admin', 'editor', 'author']],
    ['GET',    '/api/public/navigation',                   'publicNavigation', OPEN],
    ['GET',    '/api/navigation',                          'listNavigation', true, ['admin']],
    ['POST',   '/api/navigation',                          'addNavItem', true, ['admin']],
    ['PUT',    '/api/navigation/order',                    'orderNavigation', true, ['admin']],
    ['PUT',    '/api/navigation/(\\d+)',                   'updateNavItem', true, ['admin']],
    ['DELETE', '/api/navigation/(\\d+)',                   'deleteNavItem', true, ['admin']],
    ['GET',    '/api/public/sections',                     'publicSections', OPEN],
    ['GET',    '/api/homepage/sections',                   'listSections', true, ['admin', 'editor', 'author']],
    ['POST',   '/api/homepage/sections',                   'addSection', true, ['admin', 'editor']],
    ['PUT',    '/api/homepage/sections/order',             'orderSections', true, ['admin', 'editor']],
    ['GET',    '/api/homepage/sections/(\\d+)',            'showSection', true, ['admin', 'editor', 'author']],
    ['PUT',    '/api/homepage/sections/(\\d+)',            'updateSection', true, ['admin', 'editor']],
    ['DELETE', '/api/homepage/sections/(\\d+)',            'deleteSection', true, ['admin', 'editor']],
    ['POST',   '/api/homepage/sections/(\\d+)/copy',       'copySection', true, ['admin', 'editor']],
];

function meRoute(array $user): never
{
    respond(['user' => me($user)]);
}

try {
    guardRequest();
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'] === 'HEAD' ? 'GET' : $_SERVER['REQUEST_METHOD'];

    foreach ($routes as $route) {
        [$routeMethod, $pattern, $handler, $needsUser] = $route;
        if ($method !== $routeMethod || !preg_match("#^$pattern$#D", (string) $path, $matches)) {
            continue;
        }
        $args = [];
        if ($needsUser !== OPEN) {
            requireSafeConnection();
            startSession();
            $args = $needsUser ? [requireUser()] : [];
            if (isset($route[4])) {
                requireRole($args[0], ...$route[4]);
            }
            checkMutation();
        }
        foreach (array_slice($matches, 1) as $id) {
            $args[] = ctype_digit($id) ? (int) $id : $id;
        }
        $handler(...$args);
    }
    fail(404, 'This endpoint does not exist or is not converted yet.');
} catch (Throwable $e) {
    error_log((string) $e);
    fail(500, 'Server Error');
}
