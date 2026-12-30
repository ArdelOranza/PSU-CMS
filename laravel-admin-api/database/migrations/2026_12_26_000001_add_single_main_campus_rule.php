<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('campuses', 'main_flag')) return;

        if (DB::table('campuses')->where('is_main', 1)->count() > 1) {
            throw new RuntimeException('More than one main campus. Fix the data first.');
        }

        DB::statement('ALTER TABLE campuses
            ADD COLUMN main_flag TINYINT GENERATED ALWAYS AS (IF(is_main = 1, 1, NULL)) STORED,
            ADD UNIQUE KEY campuses_one_main (main_flag)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE campuses DROP INDEX campuses_one_main, DROP COLUMN main_flag');
    }
};
