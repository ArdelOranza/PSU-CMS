<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NavigationAndGlanceTest extends TestCase
{
    private const COUNTED = [
        'campuses' => 'campuses',
        'colleges' => 'colleges',
        'departments' => 'departments',
        'programs' => 'programs',
        'faculty_staff' => 'faculty',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropTables();

        foreach (array_keys(self::COUNTED) as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->increments('id');
                $table->string('status', 20)->default('active');
            });
        }
        Schema::create('homepage_settings', function (Blueprint $table): void {
            $table->bigIncrements('setting_id');
            $table->string('setting_key', 100)->unique();
            $table->longText('setting_value')->nullable();
            $table->timestamps();
        });

        $this->migration('000001_create_navigation_items_table')->up();
        $this->migration('000002_seed_default_navigation_menu')->up();
        $this->migration('000003_add_psu_glance')->up();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function test_default_menu_is_seeded_in_header_order(): void
    {
        $top = DB::table('navigation_items')->whereNull('parent_id')->orderBy('display_order')->get();

        $this->assertSame(['Home', 'News', 'Events', 'Academics', 'Faculty & Staff', 'Resources', 'Contact'], $top->pluck('label')->all());
        $this->assertSame(range(1, 7), $top->pluck('display_order')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(14, DB::table('navigation_items')->count());
        $this->assertSame(14, DB::table('navigation_items')->where('is_visible', true)->count());
    }

    public function test_running_the_migrations_again_adds_nothing(): void
    {
        $this->migration('000001_create_navigation_items_table')->up();
        $this->migration('000002_seed_default_navigation_menu')->up();
        DB::table('homepage_settings')->where('setting_key', 'glance_title')->update(['setting_value' => 'Edited']);
        $this->migration('000003_add_psu_glance')->up();

        $this->assertSame(14, DB::table('navigation_items')->count());
        $this->assertSame(7, DB::table('homepage_settings')->count());
        $this->assertSame('Edited', DB::table('homepage_settings')->where('setting_key', 'glance_title')->value('setting_value'));
    }

    public function test_top_level_order_cannot_repeat(): void
    {
        $this->expectException(QueryException::class);
        DB::table('navigation_items')->insert(['location' => 'primary', 'label' => 'Duplicate', 'display_order' => 1]);
    }

    public function test_child_order_cannot_repeat_but_other_groups_may_reuse_it(): void
    {
        DB::table('navigation_items')->insert(['location' => 'footer', 'label' => 'Home', 'display_order' => 1]);
        $news = DB::table('navigation_items')->whereNull('parent_id')->where('label', 'News')->value('nav_id');

        $this->expectException(QueryException::class);
        DB::table('navigation_items')->insert(['parent_id' => $news, 'location' => 'primary', 'label' => 'Duplicate', 'display_order' => 1]);
    }

    public function test_existing_rows_are_renumbered_before_the_rule_is_added(): void
    {
        $this->migration('000001_create_navigation_items_table')->down();
        DB::table('navigation_items')->delete();
        foreach (['B' => 5, 'A' => 0, 'C' => 5] as $label => $order) {
            DB::table('navigation_items')->insert(['location' => 'primary', 'label' => $label, 'display_order' => $order]);
        }

        $this->migration('000001_create_navigation_items_table')->up();

        $rows = DB::table('navigation_items')->orderBy('display_order')->pluck('display_order', 'label')->all();
        $this->assertSame(['A' => 1, 'B' => 2, 'C' => 3], array_map('intval', $rows));
    }

    #[DataProvider('countedTables')]
    public function test_glance_count_follows_added_and_deactivated_records(string $table, string $column): void
    {
        $count = fn (): int => (int) DB::table('v_psu_glance_stats')->value($column);
        $this->assertSame(0, $count());

        $id = DB::table($table)->insertGetId(['status' => 'active']);
        $this->assertSame(1, $count());

        DB::table($table)->where('id', $id)->update(['status' => 'inactive']);
        $this->assertSame(0, $count());
    }

    public static function countedTables(): array
    {
        $cases = [];
        foreach (self::COUNTED as $table => $column) {
            $cases[$column] = [$table, $column];
        }

        return $cases;
    }

    private function migration(string $name): object
    {
        return require database_path("migrations/2026_12_28_{$name}.php");
    }

    private function dropTables(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_psu_glance_stats');
        foreach (['navigation_items', 'homepage_settings', ...array_keys(self::COUNTED)] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
