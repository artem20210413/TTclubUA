<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Current order of the home screen, step 10 so a block can be put between two others.
     */
    private const POSITIONS = [
        'birthdays' => 10,
        'merch' => 20,
        'partners' => 30,
        'costs' => 40,
        'world_map' => 50,
        'draws' => 60,
        'bazaar' => 70,
    ];

    public function up(): void
    {
        Schema::table('home_banners', function (Blueprint $table) {
            $table->unsignedSmallInteger('position')->default(100)->after('status'); // less = higher
        });

        // Filled here, not in a seeder: deploy runs only `migrate`. A missing key (birthdays) updates nothing.
        foreach (self::POSITIONS as $key => $position) {
            DB::table('home_banners')->where('key', $key)->update(['position' => $position]);
        }
    }

    public function down(): void
    {
        Schema::table('home_banners', function (Blueprint $table) {
            $table->dropColumn('position');
        });
    }
};
