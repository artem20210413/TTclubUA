<?php

use App\Eloquent\RegistrationEloquent;
use App\Enum\EnumTypeMedia;
use App\Http\Controllers\Api\ApiException;
use App\Models\Car;
use App\Models\CarGene;
use App\Models\CarModel;
use App\Models\Color;
use App\Models\Registration;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Telegram\Sand\RegistrationSandToTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Telegram\Bot\Objects\Message;

const DECISION_ADMIN_TG_ID = 7770001;
const DECISION_CHAT_ID = -100500;
const DECISION_MESSAGE_ID = 77;

beforeEach(function () {
    Storage::fake('public');
    config([
        // Auditing is off in the console by default (tests run there). A model registers its audit
        // observer when it first boots, so this must be set before any User or Car is created.
        'audit.console' => true,
        'services.telegram.webhook_secret' => null,
        'telegram.chats.welcome' => (string) DECISION_CHAT_ID,
    ]);
    Carbon::setTestNow('2026-12-18 18:05:00');

    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'TTowner', 'guard_name' => 'web']);

    // Записуємо всі виклики Telegram API, щоб перевіряти їх після запиту.
    $this->tgCalls = [];
    $this->tgApi = Mockery::mock(Api::class);
    $this->tgApi->shouldReceive('sendMessage')->andReturnUsing(function (array $params) {
        $this->tgCalls[] = ['sendMessage', $params];

        return new Message(['message_id' => DECISION_MESSAGE_ID, 'chat' => ['id' => DECISION_CHAT_ID]]);
    })->byDefault();
    $this->tgApi->shouldReceive('answerCallbackQuery')->andReturnUsing(function (array $params) {
        $this->tgCalls[] = ['answerCallbackQuery', $params];

        return true;
    })->byDefault();
    foreach (['editMessageReplyMarkup', 'editMessageText'] as $method) {
        $this->tgApi->shouldReceive($method)->andReturnUsing(function (array $params) use ($method) {
            $this->tgCalls[] = [$method, $params];

            return new Message([]);
        })->byDefault();
    }
    app()->instance(Api::class, $this->tgApi);

    $this->admin = User::factory()->create(['name' => 'Олена Адмін', 'telegram_id' => DECISION_ADMIN_TG_ID]);
    $this->admin->assignRole('admin');
});

/** A pending application in the format of the current /register form, with a car. */
function decisionApplication(array $overrides = []): Registration
{
    $model = CarModel::query()->forceCreate(['name' => 'TT']);
    $gene = CarGene::query()->forceCreate(['name' => 'MK1']);
    $color = Color::query()->forceCreate(['name' => 'Помаранчевий', 'hex' => '#ff8800']);

    $data = array_merge([
        'name' => 'Іван Петренко',
        'phone' => '380501112233',
        'birth_date' => '1990-05-17',
        'telegram_nickname' => '@ivan_tt',
        'instagram_nickname' => 'ivan.insta',
        'occupation_description' => 'Інженер',
        'mail_address' => 'Київ, відділення 5',
        'why_tt' => 'Бо це ТТ',
        'cities_model' => [],
        'car' => [
            'model_id' => $model->id,
            'gene_id' => $gene->id,
            'color_id' => $color->id,
            'model' => ['id' => $model->id, 'name' => 'TT'],
            'gene' => ['id' => $gene->id, 'name' => 'MK1'],
            'color' => ['id' => $color->id, 'name' => 'Помаранчевий'],
            'license_plate' => 'AM6662CH',
            'personalized_license_plate' => null,
        ],
    ], $overrides);

    $registration = new Registration;
    $registration->name = $data['name'];
    $registration->setPhone($data['phone']);
    $registration->setPassword('secret-password');
    $registration->json = json_encode($data);
    $registration->save();

    return $registration->refresh();
}

/** @param  bool  $messageHasButtons  whether the pressed message still shows inline buttons */
function pressDecision($test, string $data, int $fromId = DECISION_ADMIN_TG_ID, bool $messageHasButtons = true)
{
    $message = [
        'message_id' => DECISION_MESSAGE_ID,
        'chat' => ['id' => DECISION_CHAT_ID, 'type' => 'supergroup'],
    ];
    if ($messageHasButtons) {
        $message['reply_markup'] = ['inline_keyboard' => [[['text' => '✅ Прийняти', 'callback_data' => $data]]]];
    }

    return $test->postJson('/api/telegram/webhook', [
        'update_id' => 1,
        'callback_query' => [
            'id' => 'cb-reg',
            'from' => ['id' => $fromId, 'first_name' => 'A'],
            'data' => $data,
            'message' => $message,
        ],
    ]);
}

function decisionCalls($test, string $method): array
{
    return array_values(array_map(
        fn (array $call) => $call[1],
        array_filter($test->tgCalls, fn (array $call) => $call[0] === $method),
    ));
}

function decisionToast($test): ?string
{
    $answers = decisionCalls($test, 'answerCallbackQuery');
    expect($answers)->toHaveCount(1);

    return $answers[0]['text'] ?? null;
}

function decisionButtons(array $params): array
{
    $markup = json_decode($params['reply_markup'], true);

    return collect($markup['inline_keyboard'])->flatten(1)->pluck('callback_data')->all();
}

// --- US1: a new application gets the decision message ---

test('a new application gets a decision message with both buttons right after the dossier', function () {
    $registration = decisionApplication();

    RegistrationSandToTo::send($registration);

    $sent = decisionCalls($this, 'sendMessage');
    expect($sent)->toHaveCount(2);
    expect($sent[0])->not->toHaveKey('reply_markup'); // the dossier, unchanged
    expect($sent[1]['chat_id'])->toBe((string) DECISION_CHAT_ID)
        ->and($sent[1]['text'])->toBe("📝 <b>Заявка #{$registration->id}</b> — Іван Петренко")
        ->and(decisionButtons($sent[1]))->toBe(["reg:approve:{$registration->id}", "reg:reject:{$registration->id}"]);

    $registration->refresh();
    expect($registration->telegram_chat_id)->toBe(DECISION_CHAT_ID)
        ->and($registration->telegram_message_id)->toBe(DECISION_MESSAGE_ID);
});

test('a failed decision message leaves the message ids empty', function () {
    $registration = decisionApplication();
    $this->tgApi->shouldReceive('sendMessage')->andReturnUsing(function (array $params) {
        if (isset($params['reply_markup'])) {
            throw new TelegramSDKException('Bad Request');
        }

        return new Message(['message_id' => 1, 'chat' => ['id' => DECISION_CHAT_ID]]);
    });

    RegistrationSandToTo::send($registration);

    $registration->refresh();
    expect($registration->telegram_chat_id)->toBeNull()
        ->and($registration->telegram_message_id)->toBeNull();
});

test('the applicant name is escaped in the decision message', function () {
    $registration = decisionApplication(['name' => 'Ivan <b>&</b>']);

    RegistrationSandToTo::send($registration);

    expect(decisionCalls($this, 'sendMessage')[1]['text'])
        ->toBe("📝 <b>Заявка #{$registration->id}</b> — Ivan &lt;b&gt;&amp;&lt;/b&gt;");
});

// --- US1: approving from the chat ---

test('"Прийняти" asks for confirmation and changes nothing', function () {
    $registration = decisionApplication();

    pressDecision($this, "reg:approve:{$registration->id}")->assertOk();

    $edits = decisionCalls($this, 'editMessageReplyMarkup');
    expect($edits)->toHaveCount(1)
        ->and($edits[0]['chat_id'])->toBe(DECISION_CHAT_ID)
        ->and($edits[0]['message_id'])->toBe(DECISION_MESSAGE_ID)
        ->and(decisionButtons($edits[0]))->toBe(["reg:approve-yes:{$registration->id}", "reg:back:{$registration->id}"])
        ->and(decisionToast($this))->toBe("Прийняти заявку #{$registration->id}?");

    expect($registration->refresh()->approve)->toBeFalsy()
        ->and($registration->active)->toBeTruthy()
        ->and(User::query()->count())->toBe(1);
});

test('"Ні" brings the two decision buttons back', function () {
    $registration = decisionApplication();

    pressDecision($this, "reg:back:{$registration->id}")->assertOk();

    expect(decisionButtons(decisionCalls($this, 'editMessageReplyMarkup')[0]))
        ->toBe(["reg:approve:{$registration->id}", "reg:reject:{$registration->id}"])
        ->and(decisionToast($this))->toBe('Скасовано.');
});

test('"Так" approves the application like the app does and records it in the message', function () {
    $registration = decisionApplication();

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    $registration->refresh();
    expect($registration->approve)->toBeTruthy()
        ->and($registration->active)->toBeFalsy();

    $member = User::query()->where('phone', '380501112233')->firstOrFail();
    expect($member->name)->toBe('Іван Петренко')
        ->and($member->hasRole('TTowner'))->toBeTrue()
        ->and($member->cars()->count())->toBe(1)
        ->and($member->cars()->first()->license_plate)->toBe('AM6662CH');

    $edits = decisionCalls($this, 'editMessageText');
    expect($edits)->toHaveCount(1)
        ->and($edits[0]['message_id'])->toBe(DECISION_MESSAGE_ID)
        ->and($edits[0]['text'])->toBe(
            "📝 <b>Заявка #{$registration->id}</b> — Іван Петренко\n\n"
            ."✅ Прийнято · Олена Адмін · 18.12.2026 18:05 · учасник #{$member->id}"
        )
        ->and($edits[0])->not->toHaveKey('reply_markup')
        ->and(decisionToast($this))->toBe('Заявку прийнято.');
});

test('the audit of the new member and car is signed by the admin who pressed "Так"', function () {
    $registration = decisionApplication();

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    $member = User::query()->where('phone', '380501112233')->firstOrFail();
    $audits = $member->audits()->where('event', 'created')->get()
        ->merge($member->cars()->firstOrFail()->audits()->where('event', 'created')->get());

    expect($audits)->toHaveCount(2)
        ->and($audits->pluck('user_id')->unique()->all())->toBe([$this->admin->id])
        ->and($audits->pluck('user_type')->unique()->all())->toBe([User::class]);
});

test('an application that fails the checks is not approved and keeps its buttons', function () {
    User::factory()->create(['phone' => '380501112233']);
    $registration = decisionApplication();

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    expect($registration->refresh()->approve)->toBeFalsy()
        ->and($registration->active)->toBeTruthy()
        ->and(User::query()->where('phone', '380501112233')->count())->toBe(1)
        ->and(decisionCalls($this, 'editMessageText'))->toBe([])
        ->and(decisionButtons(decisionCalls($this, 'editMessageReplyMarkup')[0]))
        ->toBe(["reg:approve:{$registration->id}", "reg:reject:{$registration->id}"])
        ->and(decisionToast($this))->toBe('Не можна прийняти: Номер телефону вже існує.');
});

test('a press on an already approved application changes nothing and shows the status', function () {
    $registration = decisionApplication();
    pressDecision($this, "reg:approve-yes:{$registration->id}");
    $this->tgCalls = [];

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    expect(User::query()->where('phone', '380501112233')->count())->toBe(1);
    $edits = decisionCalls($this, 'editMessageText');
    expect($edits)->toHaveCount(1)
        ->and($edits[0]['text'])->toEndWith("\n\n✅ Заявку вже прийнято")
        ->and($edits[0])->not->toHaveKey('reply_markup')
        ->and(decisionToast($this))->toBe('✅ Заявку вже прийнято');
});

test('a late press on a message that already shows the decision keeps its detailed line', function () {
    $registration = decisionApplication();
    pressDecision($this, "reg:approve-yes:{$registration->id}");
    $this->tgCalls = [];

    pressDecision($this, "reg:back:{$registration->id}", messageHasButtons: false)->assertOk();

    expect(decisionCalls($this, 'editMessageText'))->toBe([])
        ->and(decisionCalls($this, 'editMessageReplyMarkup'))->toBe([])
        ->and(decisionToast($this))->toBe('✅ Заявку вже прийнято');
});

test('a rejection that wins the lock stops a parallel approval from the chat', function () {
    $registration = decisionApplication();
    $stale = Registration::query()->findOrFail($registration->id);
    RegistrationEloquent::reject($registration, $this->admin, 'telegram');

    expect(fn () => RegistrationEloquent::approve($stale, $this->admin, 'telegram', onlyPending: true))
        ->toThrow(ApiException::class);
    expect(User::query()->where('phone', '380501112233')->exists())->toBeFalse()
        ->and($registration->refresh()->approve)->toBeFalsy();
});

test('pressing "Прийняти" twice does not show an error', function () {
    $registration = decisionApplication();
    $this->tgApi->shouldReceive('editMessageReplyMarkup')
        ->andThrow(new TelegramSDKException('Bad Request: message is not modified: specified new message content and reply markup are exactly the same'));

    pressDecision($this, "reg:approve:{$registration->id}")->assertOk();

    expect(decisionToast($this))->toBe("Прийняти заявку #{$registration->id}?");
});

test('approving moves the application photos to the new member and her car', function () {
    $registration = decisionApplication();
    $registration->addMedia(UploadedFile::fake()->image('avatar.jpg'))->toMediaCollection(EnumTypeMedia::PROFILE_PICTURE->value);
    $registration->addMedia(UploadedFile::fake()->image('car.jpg'))->toMediaCollection(EnumTypeMedia::PHOTO_COLLECTION->value);

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    $member = User::query()->where('phone', '380501112233')->firstOrFail();
    expect($member->getMedia(EnumTypeMedia::PROFILE_PICTURE->value))->toHaveCount(1)
        ->and($member->cars()->first()->getMedia(EnumTypeMedia::PHOTO_COLLECTION->value))->toHaveCount(1)
        ->and($registration->refresh()->getMedia(EnumTypeMedia::PROFILE_PICTURE->value))->toHaveCount(0)
        ->and($registration->getMedia(EnumTypeMedia::PHOTO_COLLECTION->value))->toHaveCount(0);
});

test('a failed approval keeps the application photos so it can be approved later', function () {
    // The plate is already registered, written in Cyrillic in the form: the checks miss it and the
    // database refuses the car, so the whole approval is rolled back.
    $registration = decisionApplication();
    $json = json_decode($registration->json, true);
    Car::query()->forceCreate([
        'license_plate' => 'AM6662CH',
        'gene_id' => $json['car']['gene_id'],
        'model_id' => $json['car']['model_id'],
    ]);
    $avatar = $registration->addMedia(UploadedFile::fake()->image('avatar.jpg'))->toMediaCollection(EnumTypeMedia::PROFILE_PICTURE->value);
    $json['car']['license_plate'] = 'АМ6662СН';
    $registration->json = json_encode($json);
    $registration->save();

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    expect(decisionToast($this))->toBe('Не вдалося виконати дію. Спробуйте ще раз.')
        ->and(User::query()->where('phone', '380501112233')->exists())->toBeFalse()
        ->and($registration->refresh()->approve)->toBeFalsy()
        ->and($registration->getMedia(EnumTypeMedia::PROFILE_PICTURE->value))->toHaveCount(1)
        ->and(file_exists($avatar->getPath()))->toBeTrue();
});

test('approving re-checks the state under the lock, so a stale copy cannot create a second member', function () {
    $registration = decisionApplication();
    $stale = Registration::query()->findOrFail($registration->id);
    RegistrationEloquent::approve($registration, $this->admin, 'telegram');

    expect(fn () => RegistrationEloquent::approve($stale, $this->admin, 'app'))
        ->toThrow(ApiException::class, 'Користувач вже створено.');
    expect(User::query()->where('phone', '380501112233')->count())->toBe(1);
});

test('a telegram error while editing does not undo the approval and the result is shown as a notice', function () {
    $registration = decisionApplication();
    $this->tgApi->shouldReceive('editMessageText')->andThrow(new TelegramSDKException('Bad Request'));

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    $member = User::query()->where('phone', '380501112233')->firstOrFail();
    expect($registration->refresh()->approve)->toBeTruthy()
        ->and(decisionToast($this))->toBe("✅ Прийнято · Олена Адмін · 18.12.2026 18:05 · учасник #{$member->id}");
});

// --- US3: only admins decide ---

test('someone who is not an active admin cannot touch the application', function (string $who) {
    $registration = decisionApplication();
    $fromId = 7770099;

    if ($who !== 'unlinked') {
        $user = User::factory()->create(['telegram_id' => $fromId, 'active' => $who !== 'deactivated admin']);
        if ($who === 'deactivated admin') {
            $user->assignRole('admin');
        }
    }

    pressDecision($this, "reg:approve-yes:{$registration->id}", $fromId)->assertOk();

    expect($registration->refresh()->approve)->toBeFalsy()
        ->and($registration->active)->toBeTruthy()
        ->and(decisionCalls($this, 'editMessageText'))->toBe([])
        ->and(decisionCalls($this, 'editMessageReplyMarkup'))->toBe([])
        ->and(decisionToast($this))->toBe('Лише адміністратор може приймати або відхиляти заявки.');
})->with(['unlinked', 'non-admin member', 'deactivated admin']);

test('a press for a deleted application removes the buttons', function () {
    $registration = decisionApplication();
    $id = $registration->id;
    $registration->delete();

    pressDecision($this, "reg:approve:{$id}")->assertOk();

    expect(json_decode(decisionCalls($this, 'editMessageReplyMarkup')[0]['reply_markup'], true))
        ->toBe(['inline_keyboard' => []])
        ->and(decisionToast($this))->toBe('Заявку не знайдено.');
});

test('malformed button data is only answered', function () {
    pressDecision($this, 'reg:approve:abc')->assertOk();

    expect(decisionCalls($this, 'editMessageText'))->toBe([])
        ->and(decisionCalls($this, 'editMessageReplyMarkup'))->toBe([])
        ->and(decisionToast($this))->toBeNull();
});

test('any other failure while handling a press shows a "try again" notice', function () {
    $registration = decisionApplication();
    $this->tgApi->shouldReceive('editMessageReplyMarkup')->andThrow(new TelegramSDKException('Bad Request'));

    pressDecision($this, "reg:approve:{$registration->id}")->assertOk();

    expect(decisionToast($this))->toBe('Не вдалося виконати дію. Спробуйте ще раз.');
});

test('decision button presses are not stored as chat messages', function () {
    $registration = decisionApplication();

    pressDecision($this, "reg:approve:{$registration->id}");

    expect(TelegramMessage::query()->count())->toBe(0);
});

// --- US2: rejecting from the chat ---

test('"Відхилити" asks for confirmation and changes nothing', function () {
    $registration = decisionApplication();

    pressDecision($this, "reg:reject:{$registration->id}")->assertOk();

    expect(decisionButtons(decisionCalls($this, 'editMessageReplyMarkup')[0]))
        ->toBe(["reg:reject-yes:{$registration->id}", "reg:back:{$registration->id}"])
        ->and(decisionToast($this))->toBe("Відхилити заявку #{$registration->id}?")
        ->and($registration->refresh()->active)->toBeTruthy();
});

test('"Так" rejects the application like deactivation in the app and records it in the message', function () {
    $registration = decisionApplication();

    pressDecision($this, "reg:reject-yes:{$registration->id}")->assertOk();

    $registration->refresh();
    expect($registration->active)->toBeFalsy()
        ->and($registration->approve)->toBeFalsy()
        ->and(User::query()->where('phone', '380501112233')->exists())->toBeFalse();

    $edits = decisionCalls($this, 'editMessageText');
    expect($edits[0]['text'])->toBe(
        "📝 <b>Заявка #{$registration->id}</b> — Іван Петренко\n\n❌ Відхилено · Олена Адмін · 18.12.2026 18:05"
    )
        ->and($edits[0])->not->toHaveKey('reply_markup')
        ->and(decisionToast($this))->toBe('Заявку відхилено.');
});

test('a press on a rejected application changes nothing and shows the status', function () {
    $registration = decisionApplication();
    pressDecision($this, "reg:reject-yes:{$registration->id}");
    $this->tgCalls = [];

    pressDecision($this, "reg:approve-yes:{$registration->id}")->assertOk();

    expect($registration->refresh()->approve)->toBeFalsy()
        ->and(decisionCalls($this, 'editMessageText')[0]['text'])->toEndWith("\n\n❌ Заявку вже відхилено")
        ->and(decisionToast($this))->toBe('❌ Заявку вже відхилено');
});

test('a rejected application is still removed by the 30-day clean-up', function () {
    $registration = decisionApplication();
    pressDecision($this, "reg:reject-yes:{$registration->id}");
    $registration->forceFill(['created_at' => now()->subDays(31)])->saveQuietly();

    $this->artisan('clear:registration 30')->assertSuccessful();

    expect(Registration::query()->find($registration->id))->toBeNull();
});
