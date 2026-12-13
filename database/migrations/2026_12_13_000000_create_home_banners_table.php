<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_banners', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('status', 16)->default('active'); // active | inactive | hidden | admin_only
            $table->timestamps();
        });

        // Rows are seeded here, not in a seeder: deploy runs only `migrate`.
        $now = now();
        DB::table('home_banners')->insert(array_map(
            fn (string $key) => ['key' => $key, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
            ['merch', 'partners', 'costs', 'world_map', 'draws', 'bazaar'],
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('home_banners');
    }
};
