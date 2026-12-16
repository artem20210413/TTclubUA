<?php

use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    config(['sanctum.inactivity_days' => 90]);
    $this->member = User::factory()->create(['active' => 1]);
});

function sessionAdmin(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function tokenUsedDaysAgo(User $user, ?int $days, int $createdDaysAgo = 0): string
{
    $newToken = $user->createToken('auth_ios');
    $newToken->accessToken->forceFill([
        'last_used_at' => $days === null ? null : now()->subDays($days),
        'created_at' => now()->subDays($createdDaysAgo),
    ])->save();

    return $newToken->plainTextToken;
}

// --- Deactivation ends sessions ---

test('an admin deactivating a member ends all their sessions', function () {
    $this->member->createToken('auth_ios');
    $this->member->createToken('tg_android');

    $this->actingAs(sessionAdmin())
        ->postJson("/api/user/{$this->member->id}/change-active")
        ->assertOk();

    expect($this->member->fresh()->active)->toBeFalsy()
        ->and($this->member->tokens()->count())->toBe(0);
});

test('reactivating a member does not touch their tokens', function () {
    $this->member->forceFill(['active' => 0])->save();
    $this->member->createToken('auth_ios');

    $this->actingAs(sessionAdmin())
        ->postJson("/api/user/{$this->member->id}/change-active")
        ->assertOk();

    expect($this->member->fresh()->active)->toBeTruthy()
        ->and($this->member->tokens()->count())->toBe(1);
});

test('leaving the club chat ends the member\'s sessions', function () {
    $this->member->createToken('auth_ios');

    // The same call TelegramActionPublicHandler makes when a member leaves the main chat.
    $this->member->setAsActive(false);

    expect($this->member->tokens()->count())->toBe(0);
});

test('a deactivated member\'s token is rejected even if it was not deleted', function () {
    $token = $this->member->createToken('auth_ios')->plainTextToken;
    // Bypasses model events, like a manual change in the database.
    User::query()->whereKey($this->member->id)->update(['active' => 0]);

    $this->withToken($token)->getJson('/api/car/my')->assertUnauthorized();
});

// --- Inactivity expiry ---

test('a token used recently keeps working', function () {
    $token = tokenUsedDaysAgo($this->member, 89, createdDaysAgo: 400);

    $this->withToken($token)->getJson('/api/car/my')->assertOk();
});

test('a token unused for more than the limit is rejected', function () {
    $token = tokenUsedDaysAgo($this->member, 91, createdDaysAgo: 400);

    $this->withToken($token)->getJson('/api/car/my')->assertUnauthorized();
});

test('a never used token older than the limit is rejected', function () {
    $token = tokenUsedDaysAgo($this->member, null, createdDaysAgo: 91);

    $this->withToken($token)->getJson('/api/car/my')->assertUnauthorized();
});

test('inactivity_days = 0 turns the expiry off', function () {
    config(['sanctum.inactivity_days' => 0]);
    $token = tokenUsedDaysAgo($this->member, 400, createdDaysAgo: 400);

    $this->withToken($token)->getJson('/api/car/my')->assertOk();
});

// --- Pruning ---

test('the prune command deletes only tokens unused for longer than the limit', function () {
    tokenUsedDaysAgo($this->member, 91, createdDaysAgo: 200);
    tokenUsedDaysAgo($this->member, null, createdDaysAgo: 91);
    tokenUsedDaysAgo($this->member, 10, createdDaysAgo: 200);
    tokenUsedDaysAgo($this->member, null, createdDaysAgo: 5);

    $this->artisan('tokens:prune-inactive')->assertSuccessful();

    expect(PersonalAccessToken::query()->count())->toBe(2);
});

test('the prune command does nothing when the expiry is off', function () {
    config(['sanctum.inactivity_days' => 0]);
    tokenUsedDaysAgo($this->member, 400, createdDaysAgo: 400);

    $this->artisan('tokens:prune-inactive')->assertSuccessful();

    expect(PersonalAccessToken::query()->count())->toBe(1);
});

test('the prune command is scheduled once a day', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'tokens:prune-inactive'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('25 3 * * *');
});
