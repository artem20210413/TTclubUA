<?php

use App\Http\Requests\User\LoginRequest;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

function attemptPasswordLogin($test, string $login, string $password)
{
    return $test->postJson('/api/login', ['login' => $login, 'password' => $password]);
}

beforeEach(function () {
    Notification::fake();
});

test('after the allowed failed attempts even the right password gets 429', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS; $i++) {
        attemptPasswordLogin($this, $user->email, 'wrong-password')->assertUnauthorized();
    }

    attemptPasswordLogin($this, $user->email, 'password')
        ->assertStatus(429)
        ->assertJsonPath('error', 0)
        ->assertJsonPath('message', fn (string $m) => str_starts_with($m, 'Забагато невдалих спроб входу.'))
        ->assertJsonMissingPath('data');
});

test('the lock ends after a minute', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS; $i++) {
        attemptPasswordLogin($this, $user->email, 'wrong-password');
    }

    $this->travel(61)->seconds();

    attemptPasswordLogin($this, $user->email, 'password')->assertOk();
});

test('a successful login resets the failed attempts', function () {
    $user = User::factory()->create();

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS - 1; $i++) {
        attemptPasswordLogin($this, $user->email, 'wrong-password');
    }
    attemptPasswordLogin($this, $user->email, 'password')->assertOk();
    // У тесті сесія спільна між запитами, і `guest` дав би 302; у реальних API-запитах сесії немає.
    auth()->logout();

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS - 1; $i++) {
        attemptPasswordLogin($this, $user->email, 'wrong-password')->assertUnauthorized();
    }
    attemptPasswordLogin($this, $user->email, 'password')->assertOk();
});

test('the limit is per login, other members are not blocked', function () {
    $victim = User::factory()->create();
    $other = User::factory()->create();

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS; $i++) {
        attemptPasswordLogin($this, $victim->email, 'wrong-password');
    }

    attemptPasswordLogin($this, $other->email, 'password')->assertOk();
});

test('the login case does not bypass the limit', function () {
    $user = User::factory()->create(['email' => 'member@example.com']);

    for ($i = 0; $i < LoginRequest::MAX_ATTEMPTS; $i++) {
        attemptPasswordLogin($this, 'MEMBER@example.com', 'wrong-password');
    }

    attemptPasswordLogin($this, 'member@example.com', 'password')->assertStatus(429);
});
