<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Added here, not in a seeder: deploy runs only `migrate`. Position 5 puts the block above all others.
        DB::table('home_banners')->insertOrIgnore([
            'key' => 'quiz',
            'status' => 'admin_only',
            'position' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('home_banners')->where('key', 'quiz')->delete();
    }
};
