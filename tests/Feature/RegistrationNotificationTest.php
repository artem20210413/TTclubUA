<?php

use App\Enum\EnumTypeMedia;
use App\Models\Registration;
use App\Notifications\RegistrationNotification;
use App\Services\Telegram\Sand\RegistrationSandToTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Telegram\Bot\Api;
use Telegram\Bot\FileUpload\InputFile;
use Telegram\Bot\Objects\Message;

beforeEach(function () {
    Storage::fake('public');
    config(['telegram.chats.welcome' => 'welcome-chat']);
});

function registrationData(array $overrides = []): array
{
    return array_merge([
        'name' => 'Іван Петренко',
        'phone' => '380501112233',
        'telegram_nickname' => '@ivan_tt',
        'instagram_nickname' => 'ivan.insta',
        'cities_model' => [['name' => 'Львів', 'country' => 'Україна']],
        'birth_date' => '2007-07-06',
        'mail_address' => 'Київ, відділення 5',
        'occupation_description' => 'Інженер',
        'why_tt' => 'Бо це ТТ',
        'car' => [
            'model' => ['name' => 'TT'],
            'gene' => ['name' => 'MK1'],
            'color' => ['name' => 'Помаранчевий'],
            'license_plate' => 'AM6662CH',
            'personalized_license_plate' => null,
        ],
    ], $overrides);
}

function registrationText(array $overrides = []): string
{
    $registration = new Registration;
    $registration->json = json_encode(registrationData($overrides));
    $registration->created_at = Carbon::parse('2026-12-18 15:20:00');

    return (new RegistrationNotification($registration))->toTelegram(null)->text;
}

/** A saved application with the given photos: [collection, file name] pairs. */
function savedRegistration(array $photos = []): Registration
{
    $registration = Registration::query()->forceCreate([
        'name' => 'Іван Петренко',
        'phone' => '380501112233',
        'password' => 'secret',
        'json' => json_encode(registrationData()),
    ]);

    foreach ($photos as [$collection, $name]) {
        $registration->addMedia(UploadedFile::fake()->image($name))->toMediaCollection($collection->value);
    }

    return $registration;
}

function mockRegistrationTelegram(): Api
{
    $api = Mockery::mock(Api::class);
    app()->instance(Api::class, $api);

    return $api;
}

it('renders the application in the dossier style', function () {
    expect(registrationText())
        ->toStartWith("🗂 <b>Іван Петренко</b>\n🆕 нова заявка · 18.12.2026 15:20\n\n")
        ->toContain('📞 <b>Телефон:</b> <code>380501112233</code>')
        ->toContain('✈️ <b>Telegram:</b> @ivan_tt')
        ->toContain('📸 <b>Instagram:</b> ivan.insta')
        ->toContain('🏙 <b>Міста:</b> Львів (Україна)')
        ->toContain('🎂 <b>Дата народження:</b> 06.07.2007')
        ->toContain('📦 <b>Адреса НП (для подарунків):</b> Київ, відділення 5')
        ->toContain('<b>💼 Рід діяльності:</b> Інженер')
        ->toContain("<b>❤️ Чому саме Audi TT?</b>\n<blockquote expandable>Бо це ТТ</blockquote>")
        ->toContain("🚘 <b>Audi TT MK1</b>\n🎨 <b>Колір:</b> Помаранчевий\n🔢 <b>Номер:</b> <code>AM6662CH</code>\n✨ <b>Індивідуальний номер:</b> —")
        ->toEndWith("\n\n<i>Пароль за необхідністю відновлюється через бота.</i>");
});

it('escapes what the applicant typed', function () {
    expect(registrationText(['name' => '<b>X</b> & Co', 'why_tt' => '<script>']))
        ->toContain('🗂 <b>&lt;b&gt;X&lt;/b&gt; &amp; Co</b>')
        ->toContain('<blockquote expandable>&lt;script&gt;</blockquote>')
        ->not->toContain('<script>');
});

it('cuts long free-text answers to 50 characters', function () {
    expect(registrationText(['why_tt' => str_repeat('а', 50).'б', 'occupation_description' => str_repeat('в', 60)]))
        ->toContain('<blockquote expandable>'.str_repeat('а', 50).'…</blockquote>')
        ->toContain('<b>💼 Рід діяльності:</b> '.str_repeat('в', 50).'…')
        ->not->toContain('аб');
});

it('shows a dash for empty fields, «пусто» for no answer and a line for no car', function () {
    expect(registrationText(['instagram_nickname' => null, 'birth_date' => null, 'why_tt' => '', 'car' => null]))
        ->toContain('📸 <b>Instagram:</b> —')
        ->toContain('🎂 <b>Дата народження:</b> —')
        ->toContain('<blockquote expandable>пусто</blockquote>')
        ->toContain("\n🚘 Немає Audi TT.\n\n<i>Пароль");
});

it('uploads the avatar first and the car photos as one album, from files not URLs', function () {
    $registration = savedRegistration([
        [EnumTypeMedia::PHOTO_COLLECTION, 'car.jpg'],
        [EnumTypeMedia::PROFILE_PICTURE, 'avatar.jpg'],
    ]);

    $api = mockRegistrationTelegram();
    $api->shouldReceive('sendMediaGroup')
        ->once()
        ->withArgs(function (array $params) {
            $media = json_decode($params['media'], true);

            return $params['chat_id'] === 'welcome-chat'
                && count($media) === 2
                && $media[0]['media'] === 'attach://photo0'
                && str_starts_with($media[0]['caption'], '🗂 <b>Іван Петренко</b>')
                && $params['photo0'] instanceof InputFile && $params['photo0']->getFilename() === 'avatar.jpg'
                && $params['photo1'] instanceof InputFile && $params['photo1']->getFilename() === 'car.jpg';
        })
        ->andReturn(new Message([]));

    RegistrationSandToTo::send($registration);
});

it('sends a single photo with sendPhoto, because an album needs at least two', function () {
    $registration = savedRegistration([[EnumTypeMedia::PROFILE_PICTURE, 'avatar.jpg']]);

    $api = mockRegistrationTelegram();
    $api->shouldNotReceive('sendMediaGroup');
    $api->shouldReceive('sendPhoto')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'welcome-chat'
            && $params['photo'] instanceof InputFile
            && $params['photo']->getFilename() === 'avatar.jpg'
            && str_starts_with($params['caption'], '🗂 <b>Іван Петренко</b>'))
        ->andReturn(new Message([]));

    RegistrationSandToTo::send($registration);
});

it('skips a photo whose file is missing', function () {
    $registration = savedRegistration([
        [EnumTypeMedia::PROFILE_PICTURE, 'avatar.jpg'],
        [EnumTypeMedia::PHOTO_COLLECTION, 'car.jpg'],
    ]);
    unlink($registration->getFirstMedia(EnumTypeMedia::PHOTO_COLLECTION->value)->getPath());

    $api = mockRegistrationTelegram();
    $api->shouldNotReceive('sendMediaGroup');
    $api->shouldReceive('sendPhoto')
        ->once()
        ->withArgs(fn (array $params) => $params['photo']->getFilename() === 'avatar.jpg')
        ->andReturn(new Message([]));

    RegistrationSandToTo::send($registration);
});

it('sends only the text when there are no photos', function () {
    $api = mockRegistrationTelegram();
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'welcome-chat'
            && str_starts_with($params['text'], '🗂 <b>Іван Петренко</b>'))
        ->andReturn(new Message(['message_id' => 1]));

    RegistrationSandToTo::send(savedRegistration());
});
