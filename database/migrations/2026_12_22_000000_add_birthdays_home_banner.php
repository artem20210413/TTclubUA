<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Rows are added here, not in a seeder: deploy runs only `migrate`.
        DB::table('home_banners')->insertOrIgnore([
            'key' => 'birthdays',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('home_banners')->where('key', 'birthdays')->delete();
    }
};
