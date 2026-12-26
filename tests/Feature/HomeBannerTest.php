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

it('seeds the home banners in the migrations: the quiz is hidden from members, the rest are active', function () {
    actingBannerUser();

    $this->getJson('/api/home-banners')
        ->assertOk()
        ->assertExactJson([
            'message' => null,
            'data' => [
                'quiz' => 'hidden',
                'merch' => 'active',
                'partners' => 'active',
                'costs' => 'active',
                'world_map' => 'active',
                'draws' => 'active',
                'bazaar' => 'active',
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

it('opens the quiz for an admin and puts it first after the migration', function () {
    actingBannerUser('admin');

    $banners = $this->getJson('/api/home-banners')->assertOk()->json('data');

    expect(array_key_first($banners))->toBe('quiz')
        ->and($banners['quiz'])->toBe('active');
});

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

function bannerKeys($test): array
{
    // assertExactJson ignores key order, so the order is checked on the keys themselves.
    return array_keys($test->getJson('/api/home-banners')->assertOk()->json('data'));
}

describe('order of home screen blocks', function () {
    it('returns keys in the current screen order after the migration', function () {
        actingBannerUser();

        expect(bannerKeys($this))->toBe(['quiz', 'merch', 'partners', 'costs', 'world_map', 'draws', 'bazaar']);
    });

    it('moves a block when its position changes in the database', function () {
        HomeBanner::where('key', 'bazaar')->update(['position' => 5]);
        actingBannerUser();

        expect(bannerKeys($this))->toBe(['bazaar', 'quiz', 'merch', 'partners', 'costs', 'world_map', 'draws']);
    });

    it('orders blocks with the same position by id', function () {
        HomeBanner::whereIn('key', ['merch', 'partners'])->update(['position' => 90]);
        actingBannerUser();

        expect(bannerKeys($this))->toBe(['quiz', 'costs', 'world_map', 'draws', 'bazaar', 'merch', 'partners']);
    });

    it('puts a block added without a position at the end', function () {
        HomeBanner::create(['key' => 'birthdays', 'status' => 'active']);
        actingBannerUser();

        expect(bannerKeys($this))->toBe(['quiz', 'merch', 'partners', 'costs', 'world_map', 'draws', 'bazaar', 'birthdays']);
    });

    it('uses the same order for content managers and regular members', function () {
        setBannerStatuses();
        HomeBanner::where('key', 'draws')->update(['position' => 5]);
        $expected = ['draws', 'quiz', 'merch', 'partners', 'costs', 'world_map', 'bazaar'];

        actingBannerUser();
        expect(bannerKeys($this))->toBe($expected);

        actingBannerUser('admin');
        expect(bannerKeys($this))->toBe($expected);
    });
});
