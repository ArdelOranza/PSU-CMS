<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CampusSeeder extends Seeder
{
    public function run(): void
    {
        $campuses = [
            'LC'  => 'Lingayen Campus',
            'UCC' => 'Urdaneta City Campus',
            'ALC' => 'Alaminos City Campus',
            'ASC' => 'Asingan Campus',
            'BYC' => 'Bayambang Campus',
            'BNC' => 'Binmaley Campus',
            'IFC' => 'Infanta Campus',
            'SCC' => 'San Carlos City Campus',
            'SMC' => 'Sta. Maria Campus',
        ];

        DB::transaction(function () use ($campuses) {
            // An earlier migration adds a placeholder "MAIN" campus to an empty table.
            // Rename it to Lingayen so records linked to it stay linked.
            if (! DB::table('campuses')->where('code', 'LC')->exists()) {
                DB::table('campuses')->where('code', 'MAIN')->update(['code' => 'LC']);
            }

            $extra = Schema::hasColumn('campuses', 'status') ? ['status' => 'active'] : [];

            foreach ($campuses as $code => $name) {
                DB::table('campuses')->updateOrInsert(['code' => $code], ['name' => $name] + $extra);
            }

            // Lingayen is the only main campus. Clear the others first.
            DB::table('campuses')->where('code', '!=', 'LC')->update(['is_main' => 0]);
            DB::table('campuses')->where('code', 'LC')->update(['is_main' => 1]);
        });
    }
}
