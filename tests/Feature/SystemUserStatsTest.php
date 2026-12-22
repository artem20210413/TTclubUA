<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

function statsAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function markFirstLogin(User $user, string $at = '2026-01-10 10:00:00'): void
{
    DB::table('users')->where('id', $user->id)->update(['app_first_login_at' => $at]);
}

it('counts authorized users by the first app login mark, not by tokens', function () {
    $admin = statsAdmin();

    // Входив, але всі сесії вже видалені (вихід, «Це не я», tokens:prune-inactive).
    $loggedInNoTokens = User::factory()->create();
    markFirstLogin($loggedInNoTokens);

    // Входив і має активну сесію.
    $loggedInWithToken = User::factory()->create();
    markFirstLogin($loggedInWithToken);
    $loggedInWithToken->createToken('auth_ios');

    // Деактивований, але колись входив: це все одно «колись заходив».
    $deactivated = User::factory()->create(['active' => false]);
    markFirstLogin($deactivated);

    // Ніколи не входив.
    User::factory()->create();

    $this->actingAs($admin);

    $this->getJson('/api/system/user-stats')
        ->assertOk()
        ->assertJsonPath('authorized_unique_users', 3);
});

it('does not count a user that has a token but no first app login mark', function () {
    $admin = statsAdmin();
    User::factory()->create()->createToken('auth_ios');

    $this->actingAs($admin);

    $this->getJson('/api/system/user-stats')
        ->assertOk()
        ->assertJsonPath('authorized_unique_users', 0);
});
