<?php

use App\Models\Registration;
use App\Models\User;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Telegram\Bot\Objects\Message;

beforeEach(function () {
    Carbon::setTestNow('2026-12-18 18:05:00');
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'TTowner', 'guard_name' => 'web']);

    $this->tgCalls = [];
    $this->tgApi = Mockery::mock(Api::class);
    foreach (['sendMessage', 'editMessageText'] as $method) {
        $this->tgApi->shouldReceive($method)->andReturnUsing(function (array $params) use ($method) {
            $this->tgCalls[] = [$method, $params];

            return new Message([]);
        })->byDefault();
    }
    app()->instance(Api::class, $this->tgApi);

    $this->admin = User::factory()->create(['name' => 'Олена Адмін']);
    $this->admin->assignRole('admin');
});

/** A pending application without a car whose decision message was posted to chat -100500. */
function apiDecisionApplication(bool $withMessage = true): Registration
{
    $registration = new Registration;
    $registration->name = 'Іван Петренко';
    $registration->setPhone('380501112233');
    $registration->setPassword('secret-password');
    $registration->json = json_encode([
        'name' => 'Іван Петренко',
        'phone' => '380501112233',
        'birth_date' => '1990-05-17',
        'telegram_nickname' => 'ivan_tt',
        'instagram_nickname' => 'ivan.insta',
        'occupation_description' => 'Інженер',
        'mail_address' => null,
        'why_tt' => null,
        'cities_model' => [],
    ]);
    if ($withMessage) {
        $registration->telegram_chat_id = -100500;
        $registration->telegram_message_id = 77;
    }
    $registration->save();

    return $registration->refresh();
}

function apiDecisionEdits($test): array
{
    return array_values(array_map(
        fn (array $call) => $call[1],
        array_filter($test->tgCalls, fn (array $call) => $call[0] === 'editMessageText'),
    ));
}

test('approving in the app keeps the response and updates the chat message', function () {
    $registration = apiDecisionApplication();

    $response = $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/approve");

    $member = User::query()->where('phone', '380501112233')->firstOrFail();
    $response->assertOk()->assertJsonPath('data.id', $member->id)->assertJsonPath('data.name', 'Іван Петренко');
    expect($registration->refresh()->approve)->toBeTruthy()
        ->and($registration->active)->toBeFalsy();

    $edits = apiDecisionEdits($this);
    expect($edits)->toHaveCount(1)
        ->and($edits[0]['chat_id'])->toBe(-100500)
        ->and($edits[0]['message_id'])->toBe(77)
        ->and($edits[0]['text'])->toBe(
            "📝 <b>Заявка #{$registration->id}</b> — Іван Петренко\n\n"
            ."✅ Прийнято · Олена Адмін · 18.12.2026 18:05 · учасник #{$member->id}"
        )
        ->and($edits[0])->not->toHaveKey('reply_markup');
});

test('validation errors keep their response and do not touch the chat', function () {
    User::factory()->create(['phone' => '380501112233']);
    $registration = apiDecisionApplication();

    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/approve")
        ->assertStatus(400)
        ->assertJsonPath('message', 'Створити неможливо')
        ->assertJsonPath('data.errors.0', 'Номер телефону вже існує.');

    expect($this->tgCalls)->toBe([]);
});

test('approving an approved application still returns 401', function () {
    $registration = apiDecisionApplication();
    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/approve")->assertOk();
    $this->tgCalls = [];

    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/approve")
        ->assertStatus(401)
        ->assertJsonPath('message', 'Користувач вже створено.');

    expect($this->tgCalls)->toBe([]);
});

test('deactivating in the app records the rejection, re-activating brings the buttons back', function () {
    $registration = apiDecisionApplication();

    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/change-active")
        ->assertOk()
        ->assertJsonPath('data.active', false);

    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/change-active")
        ->assertOk()
        ->assertJsonPath('data.active', true);

    [$rejected, $returned] = apiDecisionEdits($this);
    expect($rejected['text'])->toEndWith("\n\n❌ Відхилено · Олена Адмін · 18.12.2026 18:05")
        ->and($rejected)->not->toHaveKey('reply_markup')
        ->and($returned['text'])->toEndWith("\n\n↩️ Повернуто в роботу · Олена Адмін · 18.12.2026 18:05")
        ->and(collect(json_decode($returned['reply_markup'], true)['inline_keyboard'])->flatten(1)->pluck('callback_data')->all())
        ->toBe(["reg:approve:{$registration->id}", "reg:reject:{$registration->id}"]);
});

test('the app can still approve a deactivated application, as before', function () {
    $registration = apiDecisionApplication();
    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/change-active")->assertOk();

    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/approve")->assertOk();

    expect($registration->refresh()->approve)->toBeTruthy();
});

test('a telegram error does not change the app response', function () {
    $registration = apiDecisionApplication();
    $this->tgApi->shouldReceive('editMessageText')->andThrow(new TelegramSDKException('message to edit not found'));

    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/approve")->assertOk();

    expect($registration->refresh()->approve)->toBeTruthy();
});

test('an application without a stored message is handled as before', function () {
    $registration = apiDecisionApplication(withMessage: false);

    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/change-active")->assertOk();
    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/change-active")->assertOk();
    $this->actingAs($this->admin)->postJson("/api/registration/{$registration->id}/approve")->assertOk();

    expect($this->tgCalls)->toBe([]);
});
