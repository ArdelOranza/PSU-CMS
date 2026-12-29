<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LOCATION = 'primary';

    /**
     * Mirrors client-ui/includes/header.html: [label, url, children].
     * "@/" means "relative to the repository root", as in the header.
     * Dropdown parents have no URL; Announcements sits under News.
     */
    private const MENU = [
        ['Home', '@/client-ui/home/home-screen.html', []],
        ['News', null, [
            ['News', '@/client-ui/news/news.php'],
            ['Announcements', '@/client-ui/announcements/announcements.php'],
        ]],
        ['Events', '@/client-ui/events/events.php', []],
        ['Academics', null, [
            ['Colleges', '@/client-ui/academics/colleges.html'],
            ['Departments', '@/client-ui/academics/departments.html'],
            ['Academic Programs', '@/client-ui/academics/academic-programs.html'],
        ]],
        ['Faculty & Staff', '@/client-ui/faculty/directory.html', []],
        ['Resources', null, [
            ['Documents', '@/client-ui/resources/documents.html'],
            ['Media Library', '@/client-ui/resources/media.html'],
        ]],
        ['Contact', '@/client-ui/contact/contact.html', []],
    ];

    public function up(): void
    {
        // Never overwrite a menu that someone has already set up.
        if (DB::table('navigation_items')->where('location', self::LOCATION)->exists()) {
            return;
        }

        DB::transaction(function (): void {
            foreach (self::MENU as $position => [$label, $url, $children]) {
                $parentId = $this->insert(null, $label, $url, $position + 1);
                foreach ($children as $childPosition => [$childLabel, $childUrl]) {
                    $this->insert($parentId, $childLabel, $childUrl, $childPosition + 1);
                }
            }
        });
    }

    public function down(): void
    {
        // Seeded rows cannot be told apart from later edits, so they are kept.
    }

    private function insert(?int $parentId, string $label, ?string $url, int $order): int
    {
        return (int) DB::table('navigation_items')->insertGetId([
            'parent_id' => $parentId,
            'location' => self::LOCATION,
            'label' => $label,
            'url' => $url,
            'display_order' => $order,
            'is_visible' => true,
        ], 'nav_id');
    }
};
