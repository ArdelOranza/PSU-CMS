<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Defaults copied from the section in client-ui/home/home-screen.html. */
    private const SETTINGS = [
        'glance_title' => 'One university, many campuses',
        'glance_eyebrow' => 'PSU AT A GLANCE',
        'glance_campuses_label' => 'Campuses',
        'glance_colleges_label' => 'Colleges',
        'glance_departments_label' => 'Departments',
        'glance_programs_label' => 'Academic Programs',
        'glance_faculty_label' => 'Faculty & Staff',
    ];

    public function up(): void
    {
        $now = now();
        // insertOrIgnore keeps any value that is already saved (setting_key is unique).
        DB::table('homepage_settings')->insertOrIgnore(array_map(
            fn (string $key, string $value): array => [
                'setting_key' => $key, 'setting_value' => $value,
                'created_at' => $now, 'updated_at' => $now,
            ],
            array_keys(self::SETTINGS),
            array_values(self::SETTINGS),
        ));

        DB::statement('DROP VIEW IF EXISTS v_psu_glance_stats');
        DB::statement(<<<'SQL'
            CREATE VIEW v_psu_glance_stats AS
            SELECT
                (SELECT COUNT(*) FROM campuses      WHERE status = 'active') AS campuses,
                (SELECT COUNT(*) FROM colleges      WHERE status = 'active') AS colleges,
                (SELECT COUNT(*) FROM departments   WHERE status = 'active') AS departments,
                (SELECT COUNT(*) FROM programs      WHERE status = 'active') AS programs,
                (SELECT COUNT(*) FROM faculty_staff WHERE status = 'active') AS faculty
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS v_psu_glance_stats');
        DB::table('homepage_settings')->whereIn('setting_key', array_keys(self::SETTINGS))->delete();
    }
};
