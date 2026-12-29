<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORDER_INDEX = 'uq_nav_location_parent_order';

    public function up(): void
    {
        // Column types match psu_cms_admin.sql (signed INT) so foreign keys line up.
        if (! Schema::hasTable('navigation_items')) {
            Schema::create('navigation_items', function (Blueprint $table): void {
                $table->integer('nav_id', true);
                $table->integer('parent_id')->nullable();
                $table->integer('page_id')->nullable();
                $table->integer('updated_by')->nullable();
                $table->string('location', 50);
                $table->string('label', 100);
                $table->string('url', 500)->nullable();
                $table->integer('display_order')->default(0);
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

                $table->foreign('parent_id', 'fk_nav_parent')->references('nav_id')->on('navigation_items')->cascadeOnDelete();
                if (Schema::hasColumn('pages', 'page_id')) {
                    $table->foreign('page_id', 'fk_nav_page')->references('page_id')->on('pages')->nullOnDelete();
                }
                if (Schema::hasColumn('users', 'user_id')) {
                    $table->foreign('updated_by', 'fk_nav_updater')->references('user_id')->on('users')->nullOnDelete();
                }
            });
        }

        if (! Schema::hasColumn('navigation_items', 'is_visible')) {
            Schema::table('navigation_items', function (Blueprint $table): void {
                $table->boolean('is_visible')->default(true)->after('url');
            });
        }

        // A unique index treats every NULL as different, so top-level items
        // (parent_id NULL) could repeat an order. parent_key maps NULL to 0.
        if (! Schema::hasColumn('navigation_items', 'parent_key')) {
            $this->renumber();
            Schema::table('navigation_items', function (Blueprint $table): void {
                $table->integer('parent_key')->virtualAs('COALESCE(parent_id, 0)');
            });
            Schema::table('navigation_items', function (Blueprint $table): void {
                $table->unique(['location', 'parent_key', 'display_order'], self::ORDER_INDEX);
            });
        }
    }

    public function down(): void
    {
        // The table may predate this migration, so it and its rows are kept.
        if (Schema::hasColumn('navigation_items', 'parent_key')) {
            Schema::table('navigation_items', function (Blueprint $table): void {
                $table->dropUnique(self::ORDER_INDEX);
            });
            Schema::table('navigation_items', function (Blueprint $table): void {
                $table->dropColumn('parent_key');
            });
        }
        if (Schema::hasColumn('navigation_items', 'is_visible')) {
            Schema::table('navigation_items', function (Blueprint $table): void {
                $table->dropColumn('is_visible');
            });
        }
    }

    /** Rewrite existing rows to 1, 2, 3... per location and parent, keeping their current order. */
    private function renumber(): void
    {
        $rows = DB::table('navigation_items')
            ->orderBy('location')->orderBy('parent_id')->orderBy('display_order')->orderBy('nav_id')
            ->get(['nav_id', 'parent_id', 'location']);

        $next = [];
        foreach ($rows as $row) {
            // Lower-cased because the MySQL collation ignores case.
            $group = strtolower($row->location).'|'.($row->parent_id ?? 0);
            $next[$group] = ($next[$group] ?? 0) + 1;
            DB::table('navigation_items')->where('nav_id', $row->nav_id)->update(['display_order' => $next[$group]]);
        }
    }
};
