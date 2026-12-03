<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Read-only, unauthenticated endpoints for the public client-ui.
 * Reuses the admin JSON shapes, but only returns publishable records and
 * swaps admin-only file URLs for the public media/document routes.
 */
class PublicContentController extends Controller
{
    private function cms(): CmsContentController
    {
        return app(CmsContentController::class);
    }

    private function rows(string $method, array $params): array
    {
        return $this->cms()->{$method}(Request::create('/', 'GET', $params))->getData(true);
    }

    private function publicUrl(?string $url): string
    {
        return str_replace(['/api/media/', '/api/documents/'], ['/api/public/media/', '/api/public/documents/'], (string) $url);
    }

    public function options(): JsonResponse
    {
        $settingRows = DB::table('site_settings')
            ->whereIn('setting_key', [
                'theme_preset', 'theme_primary', 'theme_secondary', 'theme_font',
                'header_layout', 'footer_layout', 'menu_layout', 'homepage_section_order',
            ])
            ->pluck('setting_value', 'setting_key')
            ->all();

        $sectionOrder = json_decode((string) ($settingRows['homepage_section_order'] ?? ''), true);
        if (! is_array($sectionOrder) || count($sectionOrder) === 0) {
            $sectionOrder = ['banner', 'featured_news', 'announcements', 'events', 'about'];
        }

        return response()->json([
            'theme'                  => [
                'theme'     => $settingRows['theme_preset'] ?? 'classic',
                'primary'   => $settingRows['theme_primary'] ?? '',
                'secondary' => $settingRows['theme_secondary'] ?? '',
                'font'      => $settingRows['theme_font'] ?? 'inter',
            ],
            'layout'                 => [
                'header' => $settingRows['header_layout'] ?? 'logo-center',
                'footer' => $settingRows['footer_layout'] ?? 'three-columns',
                'menu'   => $settingRows['menu_layout'] ?? 'primary',
                'order'  => array_values($sectionOrder),
            ],
            'campuses'               => DB::table('campuses')->where('status', 'active')->orderBy('name')->get(['campus_id as id', 'name']),
            'departments'            => DB::table('departments')->where('status', 'active')->orderBy('name')->get(['department_id as id', 'name', 'college_id as collegeId']),
            'newsCategories'         => DB::table('news_categories')->orderBy('name')->get(['category_id as id', 'name']),
            'announcementCategories' => DB::table('announcement_categories')->orderBy('name')->get(['category_id as id', 'name']),
            'eventCategories'        => DB::table('event_categories')->orderBy('name')->get(['category_id as id', 'name']),
            'documentCategories'     => DB::table('document_categories')->orderBy('name')->get(['category_id as id', 'name']),
            'stats'                  => [
                'colleges'    => DB::table('colleges')->where('status', 'active')->count(),
                'departments' => DB::table('departments')->where('status', 'active')->count(),
                'programs'    => DB::table('programs')->where('status', 'active')->count(),
                'faculty'     => DB::table('faculty_staff')->where('status', 'active')->count(),
            ],
        ]);
    }

    public function news(): JsonResponse
    {
        $rows = array_map(function (array $n): array {
            $n['image'] = $this->publicUrl($n['image'] ?? '');
            if (! empty($n['attachment'])) {
                $n['attachment']['url'] = $this->publicUrl($n['attachment']['url'] ?? '');
            }

            return $n;
        }, $this->rows('newsIndex', ['status' => 'published']));

        return response()->json($rows);
    }

    public function announcements(): JsonResponse
    {
        $today = today()->toDateString();
        $rows  = array_filter(
            $this->rows('announcementsIndex', ['status' => 'published']),
            fn(array $a): bool => ($a['publishedAt'] === '' || $a['publishedAt'] <= $today)
                && ($a['expiresAt'] === '' || $a['expiresAt'] >= $today)
        );
        $rows = array_map(function (array $a): array {
            if (! empty($a['attachment'])) {
                $a['attachment']['url'] = $this->publicUrl($a['attachment']['url'] ?? '');
            }

            return $a;
        }, array_values($rows));

        return response()->json($rows);
    }

    public function events(): JsonResponse
    {
        $rows = array_filter($this->rows('eventsIndex', []), fn(array $e): bool => $e['state'] === 'published');
        $rows = array_map(function (array $e): array {
            $e['banner'] = $this->publicUrl($e['banner'] ?? '');

            return $e;
        }, array_values($rows));

        return response()->json($rows);
    }

    public function faculty(Request $request): JsonResponse
    {
        $rows = array_map(function (array $person): array {
            $person['photoUrl'] = $this->publicUrl($person['photoUrl'] ?? '');

            return $person;
        }, $this->rows('facultyIndex', $request->only(['q', 'college', 'department', 'status'])));

        return response()->json($rows);
    }

    public function facultyShow(int $id): JsonResponse
    {
        $person = $this->cms()->facultyShow($id)->getData(true);
        $person['photoUrl'] = $this->publicUrl($person['photoUrl'] ?? '');

        return response()->json($person);
    }

    public function documents(Request $request): JsonResponse
    {
        $rows = array_map(function (array $doc): array {
            $isPublic = ($doc['accessLevel'] ?? 'public') === 'public';
            $doc['url'] = $isPublic
                ? route('cms.public.document', ['id' => (int) $doc['id']])
                : route('cms.staff.document', ['id' => (int) $doc['id']]);

            return $doc;
        }, $this->rows('documentsIndex', $request->only(['q', 'category'])));

        return response()->json($rows);
    }


    public function media(Request $request): JsonResponse
    {
        $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $rows = array_values(array_filter(
            $this->rows('mediaIndex', $request->only(['q'])),
            static fn (array $item): bool => in_array((string) ($item['mimeType'] ?? ''), $allowed, true)
        ));
        $rows = array_map(function (array $item): array {
            $item['url'] = $this->publicUrl($item['url'] ?? '');

            return $item;
        }, $rows);

        return response()->json($rows);
    }

    public function search(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $terms = $q === '' ? [] : (preg_split('/\s+/', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $matches = static function (array $parts) use ($terms): bool {
            if ($terms === []) {
                return true;
            }
            $haystack = mb_strtolower(implode(' ', array_filter(array_map('strval', $parts))));
            foreach ($terms as $term) {
                if (! str_contains($haystack, $term)) {
                    return false;
                }
            }

            return true;
        };

        $news = array_values(array_filter(
            $this->news()->getData(true),
            static fn (array $n): bool => $matches([
                $n['title'] ?? '', $n['shortDescription'] ?? '', strip_tags((string) ($n['content'] ?? '')),
                $n['category'] ?? '', $n['campus'] ?? '', $n['author'] ?? '',
            ])
        ));

        $announcements = array_values(array_filter(
            $this->announcements()->getData(true),
            static fn (array $a): bool => $matches([
                $a['title'] ?? '', strip_tags((string) ($a['content'] ?? '')),
                $a['category'] ?? '', $a['campus'] ?? '', $a['author'] ?? '',
            ])
        ));

        $events = array_values(array_filter(
            $this->events()->getData(true),
            static fn (array $e): bool => $matches([
                $e['title'] ?? '', $e['description'] ?? '', $e['venue'] ?? '',
                $e['organizer'] ?? '', $e['categoryName'] ?? '', $e['campus'] ?? '',
            ])
        ));

        $faculty = array_values(array_filter(
            $this->faculty($request)->getData(true),
            static fn (array $f): bool => $matches([
                $f['name'] ?? '', $f['position'] ?? '', $f['department'] ?? '',
                $f['college'] ?? '', $f['campus'] ?? '', $f['email'] ?? '', $f['biography'] ?? '',
            ])
        ));

        $documents = array_values(array_filter(
            $this->documents($request)->getData(true),
            static fn (array $d): bool => $matches([
                $d['title'] ?? '', $d['fileName'] ?? '', $d['description'] ?? '', $d['categoryName'] ?? '',
            ])
        ));

        return response()->json([
            'query'         => $q,
            'news'          => array_slice($news, 0, 25),
            'announcements' => array_slice($announcements, 0, 25),
            'events'        => array_slice($events, 0, 25),
            'faculty'       => array_slice($faculty, 0, 25),
            'documents'     => array_slice($documents, 0, 25),
        ]);
    }
}
