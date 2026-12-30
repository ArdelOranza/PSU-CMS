<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $column = DB::selectOne("SELECT IS_NULLABLE AS nullable FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'events' AND COLUMN_NAME = 'description'");

        $null = $column->nullable === 'YES' ? 'NULL' : 'NOT NULL';

        DB::statement("ALTER TABLE events MODIFY description LONGTEXT
            CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci $null");
    }

    public function down(): void
    {
        // Not reversed: shrinking the column could cut off long text.
    }
};
