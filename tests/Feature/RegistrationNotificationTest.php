<?php

use App\Models\Registration;
use App\Notifications\RegistrationNotification;
use Illuminate\Support\Carbon;

function registrationText(array $overrides = []): string
{
    $registration = new Registration;
    $registration->json = json_encode(array_merge([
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
    ], $overrides));
    $registration->created_at = Carbon::parse('2026-12-18 15:20:00');

    return (new RegistrationNotification($registration))->toTelegram(null)->text;
}

it('renders the application with the registration template', function () {
    expect(registrationText())
        ->toStartWith("🗂 <b>Іван Петренко</b>\n🆕 нова заявка · 18.12.2026 15:20\n\n")
        ->toContain('📞 <b>Телефон:</b> <code>380501112233</code>')
        ->toContain('✈️ <b>Telegram:</b> @ivan_tt')
        ->toContain('📸 <b>Instagram:</b> ivan.insta')
        ->toContain('🏙 <b>Міста:</b> Львів (Україна)')
        ->toContain('🎂 <b>Дата народження:</b> 2007-07-06')
        ->toContain('📦 <b>Адреса НП (для подарунків):</b> Київ, відділення 5')
        ->toContain('<b>💼 Рід діяльності:</b> Інженер')
        ->toContain("<b>❤️ Чому саме Audi TT?</b>\n<blockquote expandable>Бо це ТТ</blockquote>")
        ->toContain('<i>Пароль за необхідністю відновлюється через бота.</i>')
        ->toContain("🚘 <b>Audi TT MK1</b>\n🎨 <b>Колір:</b> Помаранчевий\n🔢 <b>Номер:</b> <code>AM6662CH</code>\n✨ <b>Індивідуальний номер:</b> —")
        ->not->toMatch('/\{[a-z_]+\}/');
});

it('renders the no-car line when the application has no car', function () {
    expect(registrationText(['car' => null]))
        ->toEndWith('🚘 Немає Audi TT.')
        ->not->toMatch('/\{[a-z_]+\}/');
});
