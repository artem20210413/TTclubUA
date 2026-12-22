<?php

use App\Http\Resources\User\UserSmallResource;
use App\Models\FcmToken;
use App\Models\TelegramMessage;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Notification::fake();
    $this->withoutMiddleware(ThrottleRequests::class);
});

function firstLoginMember(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'phone' => formatPhoneNumber('+380501112233'),
        'telegram_id' => 4242,
    ], $attributes));
}

function loginByPassword($test, User $user, string $password = 'password')
{
    return $test->postJson('/api/login', ['login' => $user->email, 'password' => $password], ['X-Client-Platform' => 'ios']);
}

function loginByCode($test, User $user, ?string $code = null)
{
    return $test->postJson('/api/login/tg/verify', [
        'phone' => '+380501112233',
        'code' => $code ?? $user->generateAndStoreLoginCode(),
    ], ['X-Client-Platform' => 'android']);
}

function storedFirstLogin(User $user): ?string
{
    return DB::table('users')->where('id', $user->id)->value('app_first_login_at');
}

function runFirstLoginBackfill(): void
{
    (require database_path('migrations/2026_12_22_100000_add_app_first_login_at_to_users_table.php'))->backfill();
}

function tokenCreatedAt(User $user, string $createdAt): void
{
    $token = $user->createToken('auth_ios')->accessToken;
    $token->forceFill(['created_at' => $createdAt])->save();
}

function loginAlert(?int $chatId, string $createdAt, string $text = "✅ <b>Вхід в акаунт</b>\n\nСпосіб: пароль", string $direction = 'out'): void
{
    $message = TelegramMessage::create(['chat_id' => (string) $chatId, 'direction' => $direction, 'text' => $text]);
    $message->forceFill(['created_at' => $createdAt])->save();
}

describe('has_app_login in responses', function () {
    it('is false for a member who never logged in and true once the moment is set, without exposing the date', function () {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $never = User::factory()->create();
        $loggedIn = User::factory()->create();
        DB::table('users')->where('id', $loggedIn->id)->update(['app_first_login_at' => '2026-01-10 10:00:00']);

        $this->actingAs($admin);

        $response = $this->getJson("/api/user/{$never->id}")->assertOk();
        expect($response->json('data.has_app_login'))->toBeFalse()
            ->and($response->json('data'))->not->toHaveKey('app_first_login_at');

        expect($this->getJson("/api/user/{$loggedIn->id}")->assertOk()->json('data.has_app_login'))->toBeTrue();
    });

    it('is visible to a regular member in the member list', function () {
        $never = User::factory()->create();
        $loggedIn = User::factory()->create();
        DB::table('users')->where('id', $loggedIn->id)->update(['app_first_login_at' => '2026-01-10 10:00:00']);

        $this->actingAs(User::factory()->create());

        $users = collect($this->getJson('/api/user/all')->assertOk()->json('data.users'))->keyBy('id');

        expect($users[$never->id]['has_app_login'])->toBeFalse()
            ->and($users[$loggedIn->id]['has_app_login'])->toBeTrue();
    });

    it('is in the short member card too', function () {
        $user = User::factory()->create();

        expect((new UserSmallResource($user))->toArray(request()))->toHaveKey('has_app_login', false);
    });
});

describe('recording the first login', function () {
    it('sets the moment on the first password login and returns has_app_login true', function () {
        $this->travelTo(Carbon::parse('2026-12-22 10:00:00'));
        $user = firstLoginMember();

        loginByPassword($this, $user)->assertOk()->assertJsonPath('data.user.has_app_login', true);

        expect(storedFirstLogin($user))->toBe('2026-12-22 10:00:00');
    });

    it('sets the moment on the first Telegram-code login and returns has_app_login true', function () {
        $this->travelTo(Carbon::parse('2026-12-22 11:00:00'));
        $user = firstLoginMember();

        loginByCode($this, $user)->assertOk()->assertJsonPath('data.user.has_app_login', true);

        expect(storedFirstLogin($user))->toBe('2026-12-22 11:00:00');
    });

    it('keeps the first moment on later logins by any method', function () {
        $this->travelTo(Carbon::parse('2026-12-22 10:00:00'));
        $user = firstLoginMember();
        loginByPassword($this, $user)->assertOk();

        $this->travelTo(Carbon::parse('2026-12-23 09:00:00'));
        loginByCode($this, $user)->assertOk()->assertJsonPath('data.user.has_app_login', true);
        // /api/login has the `guest` middleware; in one test the first Auth::attempt stays logged in the session.
        $this->flushSession();
        auth()->forgetGuards();
        loginByPassword($this, $user)->assertOk()->assertJsonPath('data.user.has_app_login', true);

        expect(storedFirstLogin($user))->toBe('2026-12-22 10:00:00');
    });

    it('changes neither updated_at nor the audit trail', function () {
        config(['audit.console' => true]);
        $this->travelTo(Carbon::parse('2026-12-20 08:00:00'));
        $user = firstLoginMember();
        $auditsBefore = $user->audits()->count();
        expect($auditsBefore)->toBeGreaterThan(0); // auditing is really on: the creation was recorded

        $this->travelTo(Carbon::parse('2026-12-22 10:00:00'));
        loginByPassword($this, $user)->assertOk();

        expect(storedFirstLogin($user))->toBe('2026-12-22 10:00:00')
            ->and($user->fresh()->updated_at->toDateTimeString())->toBe('2026-12-20 08:00:00')
            ->and($user->audits()->count())->toBe($auditsBefore);
    });

    it('records nothing for a wrong password, a wrong code or a deactivated member', function () {
        $user = firstLoginMember();
        $code = $user->generateAndStoreLoginCode();

        loginByPassword($this, $user, 'wrong-password')->assertUnauthorized();
        loginByCode($this, $user, $code === '0000' ? '1111' : '0000')->assertNotFound();
        expect(storedFirstLogin($user))->toBeNull();

        $inactive = User::factory()->create(['active' => 0]);
        loginByPassword($this, $inactive)->assertUnauthorized();
        expect(storedFirstLogin($inactive))->toBeNull();
    });

    it('records nothing for a deactivated member with a valid code or after too many wrong codes', function () {
        config(['auth.login_code.max_attempts' => 1]);
        $user = firstLoginMember(['active' => 0]);
        loginByCode($this, $user)->assertNotFound();
        expect(storedFirstLogin($user))->toBeNull();

        User::whereKey($user->id)->update(['active' => 1]);
        $code = $user->generateAndStoreLoginCode();
        loginByCode($this, $user, $code === '0000' ? '1111' : '0000')->assertNotFound();
        loginByCode($this, $user, $code)->assertStatus(429);

        expect(storedFirstLogin($user))->toBeNull();
    });

    it('keeps the stored moment when a concurrent login has already set it', function () {
        $user = firstLoginMember();
        $stale = User::find($user->id); // loaded before the other login
        DB::table('users')->where('id', $user->id)->update(['app_first_login_at' => '2026-12-22 09:59:59']);

        $this->travelTo(Carbon::parse('2026-12-22 10:00:00'));
        $stale->markAppLogin();

        expect(storedFirstLogin($user))->toBe('2026-12-22 09:59:59')
            ->and($stale->hasAppLogin())->toBeTrue()
            ->and($stale->app_first_login_at->toDateTimeString())->toBe('2026-12-22 09:59:59')
            ->and($stale->isDirty())->toBeFalse();
    });
});

describe('filling in members who logged in before', function () {
    it('takes the earliest Sanctum token', function () {
        $user = User::factory()->create();
        tokenCreatedAt($user, '2026-05-01 10:00:00');
        tokenCreatedAt($user, '2026-03-01 10:00:00');

        runFirstLoginBackfill();

        expect(storedFirstLogin($user))->toBe('2026-03-01 10:00:00');
    });

    it('ignores tokens of other token owners with the same id', function () {
        $user = User::factory()->create();
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => 'App\\Models\\Partner',
            'tokenable_id' => $user->id,
            'name' => 'other',
            'token' => hash('sha256', 'other-owner'),
            'created_at' => '2026-03-01 10:00:00',
            'updated_at' => '2026-03-01 10:00:00',
        ]);

        runFirstLoginBackfill();

        expect(storedFirstLogin($user))->toBeNull();
    });

    it('takes the push-notification registration of the current owner of the device', function () {
        $user = User::factory()->create();
        // The row was created for another member earlier and re-assigned when this member logged in on the device.
        DB::table('fcm_tokens')->insert([
            'user_id' => $user->id,
            'token' => 'fcm-token',
            'platform' => 'ios',
            'active' => true,
            'created_at' => '2026-01-01 08:00:00',
            'updated_at' => '2026-04-02 12:00:00',
        ]);

        runFirstLoginBackfill();

        expect(storedFirstLogin($user))->toBe('2026-04-02 12:00:00');
    });

    it('takes the Telegram login alert, current and old text', function (string $text) {
        $user = User::factory()->create(['telegram_id' => 5151]);
        loginAlert(5151, '2026-11-20 18:00:00', $text);

        runFirstLoginBackfill();

        expect(storedFirstLogin($user))->toBe('2026-11-20 18:00:00');
    })->with([
        'Вхід в акаунт' => "✅ <b>Вхід в акаунт</b>\n\nСпосіб: код Telegram",
        'Авторизація успішна' => "✅ <b>Авторизація успішна</b>\n\nПристрій: ios",
    ]);

    it('ignores incoming messages, code messages and alerts sent to another chat', function () {
        $user = User::factory()->create(['telegram_id' => 5151]);
        loginAlert(5151, '2026-11-20 18:00:00', 'Вхід в акаунт', 'in');
        loginAlert(5151, '2026-11-20 18:00:00', "<b>Ваш код для входу</b>\n<code>1234</code>");
        loginAlert(9999, '2026-11-20 18:00:00');

        runFirstLoginBackfill();

        expect(storedFirstLogin($user))->toBeNull();
    });

    it('takes the earliest of all traces', function () {
        $user = User::factory()->create(['telegram_id' => 5151]);
        tokenCreatedAt($user, '2026-06-01 10:00:00');
        $this->travelTo(Carbon::parse('2026-05-01 10:00:00'));
        FcmToken::create(['user_id' => $user->id, 'token' => 'fcm-token', 'active' => true]);
        $this->travelBack();
        loginAlert(5151, '2026-04-01 10:00:00');

        runFirstLoginBackfill();

        expect(storedFirstLogin($user))->toBe('2026-04-01 10:00:00');
    });

    it('leaves members without traces empty, keeps set moments and is safe to repeat', function () {
        $without = User::factory()->create(['telegram_id' => null]);
        $alreadySet = User::factory()->create();
        DB::table('users')->where('id', $alreadySet->id)->update(['app_first_login_at' => '2026-12-01 10:00:00']);
        tokenCreatedAt($alreadySet, '2026-01-01 10:00:00');

        runFirstLoginBackfill();
        runFirstLoginBackfill();

        expect(storedFirstLogin($without))->toBeNull()
            ->and(storedFirstLogin($alreadySet))->toBe('2026-12-01 10:00:00');
    });
});
