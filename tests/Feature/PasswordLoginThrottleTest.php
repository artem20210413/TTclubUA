<?php

use App\Http\Requests\User\LoginRequest;
use App\Models\User;
use App\Notifications\LoginLockedNotification;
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

function failPasswordLoginTimes($test, string $login, int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        attemptPasswordLogin($test, $login, 'wrong-password');
    }
}

test('a member gets a telegram message when the password login gets locked', function () {
    $user = User::factory()->create(['telegram_id' => 4343]);

    failPasswordLoginTimes($this, $user->email, LoginRequest::MAX_ATTEMPTS - 1);
    Notification::assertNotSentTo($user, LoginLockedNotification::class);

    attemptPasswordLogin($this, $user->email, 'wrong-password')->assertUnauthorized();

    Notification::assertSentToTimes($user, LoginLockedNotification::class, 1);
    Notification::assertSentTo($user, LoginLockedNotification::class, function ($notification) use ($user) {
        $text = $notification->toTelegram($user)->text;

        return str_contains($text, 'Невдалі спроби входу')
            && str_contains($text, 'Хтось '.LoginRequest::MAX_ATTEMPTS.' разів')
            && str_contains($text, 'IP: 127.0.0.1')
            && str_contains($text, '/setpassword');
    });
});

test('attempts during the lock send no more messages', function () {
    $user = User::factory()->create(['telegram_id' => 4343]);

    failPasswordLoginTimes($this, $user->email, LoginRequest::MAX_ATTEMPTS + 3);

    Notification::assertSentToTimes($user, LoginLockedNotification::class, 1);
});

test('a member is told about lockouts at most once an hour', function () {
    $user = User::factory()->create(['telegram_id' => 4343]);

    failPasswordLoginTimes($this, $user->email, LoginRequest::MAX_ATTEMPTS);
    $this->travel(2)->minutes();
    failPasswordLoginTimes($this, $user->email, LoginRequest::MAX_ATTEMPTS);

    Notification::assertSentToTimes($user, LoginLockedNotification::class, 1);

    $this->travel(61)->minutes();
    failPasswordLoginTimes($this, $user->email, LoginRequest::MAX_ATTEMPTS);

    Notification::assertSentToTimes($user, LoginLockedNotification::class, 2);
});

test('no lockout message without telegram, for a deactivated member or an unknown login', function () {
    $noTelegram = User::factory()->create(['telegram_id' => null]);
    $deactivated = User::factory()->create(['telegram_id' => 4343, 'active' => 0]);

    failPasswordLoginTimes($this, $noTelegram->email, LoginRequest::MAX_ATTEMPTS);
    failPasswordLoginTimes($this, $deactivated->email, LoginRequest::MAX_ATTEMPTS);
    failPasswordLoginTimes($this, 'nobody@example.com', LoginRequest::MAX_ATTEMPTS);

    Notification::assertNothingSent();
});
