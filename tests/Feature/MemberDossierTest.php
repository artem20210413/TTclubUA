<?php

use App\Enum\EnumTypeMedia;
use App\Models\Car;
use App\Models\CarGene;
use App\Models\CarModel;
use App\Models\City;
use App\Models\TelegramMessage;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramSDKException;
use Telegram\Bot\Objects\Message;

beforeEach(function () {
    Storage::fake('public');
    config(['telegram.chats.welcome' => 'welcome-chat']);
});

function dossierAdmin(?int $telegramId = 555): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['telegram_id' => $telegramId]);
    $admin->assignRole('admin');

    return $admin;
}

function dossierMember(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'name' => 'Іван Петренко',
        'phone' => '+380501112233',
        'email' => 'ivan@example.com',
        'birth_date' => '1990-05-17',
        'telegram_nickname' => 'ivan_tt',
        'instagram_nickname' => 'ivan.insta',
        'occupation_description' => 'Інженер',
        'mail_address' => 'Київ, відділення 5',
        'why_tt' => 'Бо це ТТ',
    ], $attributes));
}

function dossierCar(User $owner, bool $active = true, string $plate = 'AA0001AA'): Car
{
    return Car::query()->forceCreate([
        'user_id' => $owner->id,
        'gene_id' => CarGene::query()->forceCreate(['name' => '8J'])->id,
        'model_id' => CarModel::query()->forceCreate(['name' => 'TT Roadster'])->id,
        'license_plate' => $plate,
        'active' => $active,
    ]);
}

function dossierPhoto(Car|User $model, EnumTypeMedia $collection, string $name = 'photo.jpg'): \Spatie\MediaLibrary\MediaCollections\Models\Media
{
    return $model->addMedia(UploadedFile::fake()->image($name))->toMediaCollection($collection->value);
}

function mockDossierTelegram(): Api
{
    $api = Mockery::mock(Api::class);
    app()->instance(Api::class, $api);

    return $api;
}

/** Expects exactly one dossier text in the admin's chat and hands its text to $inspect. */
function expectDossierText(Api $api, ?Closure $inspect = null, string $chatId = '555'): void
{
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(function (array $params) use ($inspect, $chatId) {
            if ((string) $params['chat_id'] !== $chatId) {
                return false;
            }

            if ($inspect) {
                $inspect($params['text']);
            }

            return true;
        })
        ->andReturn(new Message(['message_id' => 1]));
}

function requestDossier(User $admin, User $member)
{
    return test()->actingAs($admin)->postJson("/api/user/{$member->id}/resend-dossier");
}

// --- US1: the admin gets the member's current dossier in their private chat ---

it('sends the current profile and all cars to the requesting admin only', function () {
    $admin = dossierAdmin();
    $member = dossierMember();
    $city = City::factory()->create(['name' => 'Львів', 'country' => 'Україна']);
    $member->cities()->attach($city);
    dossierCar($member, true, 'AA1111AA');
    dossierCar($member, false, 'BB2222BB');

    $text = null;
    $api = mockDossierTelegram();
    expectDossierText($api, function (string $t) use (&$text) {
        $text = $t;
    });
    $api->shouldNotReceive('sendMediaGroup');
    $api->shouldNotReceive('sendPhoto');

    requestDossier($admin, $member)
        ->assertOk()
        ->assertJsonPath('message', 'Досьє надіслано вам у Telegram.');

    expect($text)
        ->toStartWith("🗂 <b>Іван Петренко</b> (#{$member->id})\n🟢 активний · профіль створено ".$member->created_at->format('d.m.Y'))
        ->toContain('<b>Телефон:</b> <code>+380501112233</code>')
        ->not->toContain('ivan@example.com')
        ->toContain('<b>Міста:</b> Львів (Україна)')
        ->toContain('<b>Дата народження:</b> 17.05.1990')
        ->toContain('<b>Telegram:</b> @ivan_tt')
        ->toContain('<b>Instagram:</b> ivan.insta')
        ->toContain('<b>💼 Рід діяльності:</b> Інженер')
        ->toContain('<b>Адреса НП (для подарунків):</b> Київ, відділення 5')
        ->toContain("<b>❤️ Чому саме Audi TT?</b>\n<blockquote expandable>Бо це ТТ</blockquote>")
        ->toContain('<b>Номер:</b> <code>AA1111AA</code>')
        ->toContain('<b>Номер:</b> <code>BB2222BB</code>')
        ->and(substr_count($text, '(неактивне)'))->toBe(1);
});

it('never posts the dossier to the welcome chat', function () {
    $admin = dossierAdmin();
    $member = dossierMember();

    $api = mockDossierTelegram();
    expectDossierText($api);
    $api->shouldNotReceive('sendMessage')->withArgs(fn (array $params) => $params['chat_id'] === 'welcome-chat');

    requestDossier($admin, $member)->assertOk();
});

it('shows values edited after registration', function () {
    $admin = dossierAdmin();
    $member = dossierMember();
    $member->update(['phone' => '+380679998877']);

    $api = mockDossierTelegram();
    expectDossierText($api, fn (string $t) => expect($t)->toContain('+380679998877')->not->toContain('+380501112233'));

    requestDossier($admin, $member)->assertOk();
});

it('sends the dossier of a deactivated member with that status', function () {
    $admin = dossierAdmin();
    $member = dossierMember(['active' => 0]);

    $api = mockDossierTelegram();
    expectDossierText($api, fn (string $t) => expect($t)->toContain('🔴 деактивований'));

    requestDossier($admin, $member)->assertOk();
});

it('says the member has no Audi TT when there are no cars', function () {
    $admin = dossierAdmin();
    $member = dossierMember();

    $api = mockDossierTelegram();
    expectDossierText($api, fn (string $t) => expect($t)->toContain('🚘 Немає Audi TT.'));

    requestDossier($admin, $member)->assertOk();
});

it('escapes member-entered html', function () {
    $admin = dossierAdmin();
    $member = dossierMember(['name' => '<b>X</b> & Co']);

    $api = mockDossierTelegram();
    expectDossierText($api, fn (string $t) => expect($t)->toContain('&lt;b&gt;X&lt;/b&gt; &amp; Co')->not->toContain('<b>X</b>'));

    requestDossier($admin, $member)->assertOk();
});

it('cuts free-text answers to 500 characters', function () {
    $admin = dossierAdmin();
    $member = dossierMember(['why_tt' => str_repeat('а', 500).str_repeat('б', 200)]);

    $api = mockDossierTelegram();
    expectDossierText($api, fn (string $t) => expect($t)->toContain(str_repeat('а', 500).'…')->not->toContain('б'));

    requestDossier($admin, $member)->assertOk();
});

it('shows empty fields as a dash and an empty "why Audi TT" as «пусто»', function () {
    $admin = dossierAdmin();
    $member = dossierMember(['instagram_nickname' => null, 'mail_address' => '  ', 'why_tt' => null]);

    $api = mockDossierTelegram();
    expectDossierText($api, fn (string $t) => expect($t)
        ->toContain('<b>Instagram:</b> —')
        ->toContain('<b>Адреса НП (для подарунків):</b> —')
        ->toContain('<blockquote expandable>пусто</blockquote>'));

    requestDossier($admin, $member)->assertOk();
});

it('sends the avatar and active car photos as one album after the text', function () {
    $admin = dossierAdmin();
    $member = dossierMember();
    dossierPhoto($member, EnumTypeMedia::PROFILE_PICTURE);
    dossierPhoto(dossierCar($member, true, 'AA1111AA'), EnumTypeMedia::PHOTO_COLLECTION);
    dossierPhoto(dossierCar($member, false, 'BB2222BB'), EnumTypeMedia::PHOTO_COLLECTION);

    $api = mockDossierTelegram();
    expectDossierText($api);
    $api->shouldReceive('sendMediaGroup')
        ->once()
        ->withArgs(fn (array $params) => (string) $params['chat_id'] === '555'
            && count(json_decode($params['media'], true)) === 2
            && ! isset(json_decode($params['media'], true)[0]['caption']))
        ->andReturn(new Message([]));
    $api->shouldNotReceive('sendPhoto');

    requestDossier($admin, $member)->assertOk();
});

it('sends the text first, then the album with the avatar first, and logs both', function () {
    $admin = dossierAdmin();
    $member = dossierMember();
    dossierPhoto(dossierCar($member), EnumTypeMedia::PHOTO_COLLECTION, 'car.jpg');
    dossierPhoto($member, EnumTypeMedia::PROFILE_PICTURE, 'avatar.jpg');

    $api = mockDossierTelegram();
    $api->shouldReceive('sendMessage')->once()->ordered()->andReturn(new Message(['message_id' => 1]));
    $api->shouldReceive('sendMediaGroup')
        ->once()
        ->ordered()
        ->withArgs(fn (array $params) => $params['photo0']->getFilename() === 'avatar.jpg'
            && $params['photo1']->getFilename() === 'car.jpg')
        ->andReturn(new Message([]));

    requestDossier($admin, $member)->assertOk();

    expect(TelegramMessage::where('chat_id', '555')->count())->toBe(2);
});

it('goes to the test chat in a local environment', function () {
    config(['app.env' => 'local', 'telegram.chats.test_bot_2' => 'test-chat']);
    $admin = dossierAdmin();
    $member = dossierMember();

    $api = mockDossierTelegram();
    expectDossierText($api, null, 'test-chat');

    requestDossier($admin, $member)->assertOk();
});

it('sends a single photo on its own', function () {
    $admin = dossierAdmin();
    $member = dossierMember();
    dossierPhoto($member, EnumTypeMedia::PROFILE_PICTURE);

    $api = mockDossierTelegram();
    expectDossierText($api);
    $api->shouldReceive('sendPhoto')->once()->withArgs(fn (array $params) => (string) $params['chat_id'] === '555')->andReturn(new Message([]));
    $api->shouldNotReceive('sendMediaGroup');

    requestDossier($admin, $member)->assertOk();
});

it('sends at most 10 photos', function () {
    $admin = dossierAdmin();
    $member = dossierMember();
    $car = dossierCar($member);
    foreach (range(1, 12) as $i) {
        dossierPhoto($car, EnumTypeMedia::PHOTO_COLLECTION);
    }

    $api = mockDossierTelegram();
    expectDossierText($api);
    $api->shouldReceive('sendMediaGroup')
        ->once()
        ->withArgs(fn (array $params) => count(json_decode($params['media'], true)) === 10)
        ->andReturn(new Message([]));

    requestDossier($admin, $member)->assertOk();
});

it('skips photos whose file is missing', function () {
    $admin = dossierAdmin();
    $member = dossierMember();
    dossierPhoto($member, EnumTypeMedia::PROFILE_PICTURE);
    $lost = dossierPhoto(dossierCar($member), EnumTypeMedia::PHOTO_COLLECTION);
    unlink($lost->getPath());

    $api = mockDossierTelegram();
    expectDossierText($api);
    $api->shouldReceive('sendPhoto')->once()->andReturn(new Message([]));
    $api->shouldNotReceive('sendMediaGroup');

    requestDossier($admin, $member)->assertOk();
});

// --- US2: the admin sees why a dossier was not delivered ---

function failDossierText(Api $api, Throwable $error): void
{
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => (string) $params['chat_id'] === '555')
        ->andThrow($error);
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat')
        ->andReturn(new Message([]));
}

it('refuses an admin without a linked Telegram account', function () {
    $admin = dossierAdmin(null);
    $member = dossierMember();

    $api = mockDossierTelegram();
    $api->shouldNotReceive('sendMessage');

    requestDossier($admin, $member)
        ->assertStatus(422)
        ->assertJsonPath('error', 1)
        ->assertJsonPath('message', "У вашому профілі не прив'язано Telegram. Поділіться контактом із ботом клубу й спробуйте ще раз.");
});

it('tells the admin to start the bot when Telegram answers 403, and alerts the system-errors chat', function () {
    config(['telegram.chats.system_errors' => 'errors-chat']);
    $admin = dossierAdmin();
    $member = dossierMember();

    $api = mockDossierTelegram();
    failDossierText($api, new TelegramSDKException('Forbidden: bot was blocked by the user', 403));

    requestDossier($admin, $member)
        ->assertStatus(502)
        ->assertJsonPath('error', 2)
        ->assertJsonPath('message', 'Бот не може написати вам у Telegram. Відкрийте бота клубу, натисніть «Start» і спробуйте ще раз.');
});

it('tells the admin to start the bot when the chat is not found', function () {
    config(['telegram.chats.system_errors' => 'errors-chat']);
    $admin = dossierAdmin();
    $member = dossierMember();

    $api = mockDossierTelegram();
    failDossierText($api, new TelegramSDKException('Bad Request: chat not found', 400));

    requestDossier($admin, $member)
        ->assertStatus(502)
        ->assertJsonPath('error', 2);
});

it('reports any other Telegram failure and sends no photos', function () {
    config(['telegram.chats.system_errors' => 'errors-chat']);
    $admin = dossierAdmin();
    $member = dossierMember();
    dossierPhoto($member, EnumTypeMedia::PROFILE_PICTURE);

    $api = mockDossierTelegram();
    failDossierText($api, new TelegramSDKException('Internal Server Error', 500));
    $api->shouldNotReceive('sendPhoto');
    $api->shouldNotReceive('sendMediaGroup');

    requestDossier($admin, $member)
        ->assertStatus(502)
        ->assertJsonPath('error', 3)
        ->assertJsonPath('message', 'Не вдалося надіслати досьє в Telegram. Спробуйте пізніше.');
});

it('reports a failure that did not come from Telegram, but not a Telegram one', function () {
    Exceptions::fake();
    config(['telegram.chats.system_errors' => 'errors-chat']);
    $admin = dossierAdmin();
    $member = dossierMember();
    dossierPhoto($member, EnumTypeMedia::PROFILE_PICTURE);

    $api = mockDossierTelegram();
    expectDossierText($api);
    $api->shouldReceive('sendPhoto')->once()->andThrow(new LogicException('broken payload'));
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat')
        ->andReturn(new Message([]));

    requestDossier($admin, $member)->assertStatus(502)->assertJsonPath('error', 4);

    Exceptions::assertReported(LogicException::class);
    Exceptions::assertNotReported(TelegramSDKException::class);
});

it('says the text was sent when only the photos failed', function () {
    config(['telegram.chats.system_errors' => 'errors-chat']);
    $admin = dossierAdmin();
    $member = dossierMember();
    dossierPhoto($member, EnumTypeMedia::PROFILE_PICTURE);
    dossierPhoto(dossierCar($member), EnumTypeMedia::PHOTO_COLLECTION);

    $api = mockDossierTelegram();
    expectDossierText($api);
    $api->shouldReceive('sendMediaGroup')->once()->andThrow(new TelegramSDKException('Bad Request: wrong file', 400));
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat')
        ->andReturn(new Message([]));

    requestDossier($admin, $member)
        ->assertStatus(502)
        ->assertJsonPath('error', 4)
        ->assertJsonPath('message', 'Текст досьє надіслано, але фото надіслати не вдалося.');
});

it('does not report success when there is no chat to send to', function () {
    config(['app.env' => 'local', 'telegram.chats.test_bot_2' => null]);
    $admin = dossierAdmin();
    $member = dossierMember();

    $api = mockDossierTelegram();
    $api->shouldNotReceive('sendMessage');

    requestDossier($admin, $member)
        ->assertStatus(502)
        ->assertJsonPath('error', 3);
});

// --- US3: only admins, and not twice in a row ---

it('refuses a member without the admin role', function () {
    $member = dossierMember();

    $api = mockDossierTelegram();
    $api->shouldNotReceive('sendMessage');

    test()->actingAs(User::factory()->create(['telegram_id' => 777]))
        ->postJson("/api/user/{$member->id}/resend-dossier")
        ->assertForbidden();
});

it('refuses a copywriter', function () {
    Role::firstOrCreate(['name' => 'copywriter', 'guard_name' => 'web']);
    $copywriter = User::factory()->create(['telegram_id' => 777]);
    $copywriter->assignRole('copywriter');
    $member = dossierMember();

    $api = mockDossierTelegram();
    $api->shouldNotReceive('sendMessage');

    test()->actingAs($copywriter)
        ->postJson("/api/user/{$member->id}/resend-dossier")
        ->assertForbidden();
});

it('refuses a guest', function () {
    $member = dossierMember();

    $api = mockDossierTelegram();
    $api->shouldNotReceive('sendMessage');

    test()->postJson("/api/user/{$member->id}/resend-dossier")->assertUnauthorized();
});

it('refuses a second request for the same member within 10 seconds', function () {
    $admin = dossierAdmin();
    $member = dossierMember();

    $api = mockDossierTelegram();
    expectDossierText($api);

    requestDossier($admin, $member)->assertOk();
    requestDossier($admin, $member)
        ->assertStatus(429)
        ->assertJsonPath('message', 'Такий запит вже був нещодавно. Спробуйте пізніше.');
});

it('does not block requests for different members', function () {
    $admin = dossierAdmin();
    $first = dossierMember(['email' => 'first@example.com', 'phone' => '+380500000001']);
    $second = dossierMember(['email' => 'second@example.com', 'phone' => '+380500000002']);

    $api = mockDossierTelegram();
    $api->shouldReceive('sendMessage')->twice()->andReturn(new Message(['message_id' => 1]));

    requestDossier($admin, $first)->assertOk();
    requestDossier($admin, $second)->assertOk();
});
