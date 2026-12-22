<?php

use App\Models\HomeBanner;
use App\Models\User;
use Spatie\Permission\Models\Role;

function actingBannerUser(?string $role = null): User
{
    $user = User::factory()->create();

    if ($role !== null) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user->assignRole($role);
    }

    test()->actingAs($user);

    return $user;
}

it('seeds all home banners as active in the migrations', function () {
    actingBannerUser();

    $this->getJson('/api/home-banners')
        ->assertOk()
        ->assertExactJson([
            'message' => null,
            'data' => [
                'merch' => 'active',
                'partners' => 'active',
                'costs' => 'active',
                'world_map' => 'active',
                'draws' => 'active',
                'bazaar' => 'active',
                'birthdays' => 'active',
            ],
        ]);
});

function setBannerStatuses(): void
{
    HomeBanner::where('key', 'partners')->update(['status' => 'inactive']);
    HomeBanner::where('key', 'bazaar')->update(['status' => 'hidden']);
    HomeBanner::where('key', 'draws')->update(['status' => 'admin_only']);
}

it('shows inactive as inactive and hides hidden and admin_only banners for a regular user', function () {
    setBannerStatuses();
    actingBannerUser();

    $this->getJson('/api/home-banners')
        ->assertOk()
        ->assertJsonPath('data.merch', 'active')
        ->assertJsonPath('data.partners', 'inactive')
        ->assertJsonPath('data.bazaar', 'hidden')
        ->assertJsonPath('data.draws', 'hidden');
});

it('opens inactive and admin_only banners but keeps hidden ones hidden for content managers', function (string $role) {
    setBannerStatuses();
    actingBannerUser($role);

    $this->getJson('/api/home-banners')
        ->assertOk()
        ->assertJsonPath('data.merch', 'active')
        ->assertJsonPath('data.partners', 'active')
        ->assertJsonPath('data.draws', 'active')
        ->assertJsonPath('data.bazaar', 'hidden');
})->with(['admin', 'head-copywriter', 'copywriter']);

it('does not treat other roles as content managers', function () {
    setBannerStatuses();
    actingBannerUser('TTowner');

    $this->getJson('/api/home-banners')
        ->assertOk()
        ->assertJsonPath('data.partners', 'inactive')
        ->assertJsonPath('data.draws', 'hidden');
});

it('requires authentication', function () {
    $this->getJson('/api/home-banners')->assertUnauthorized();
});
