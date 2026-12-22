<?php

use App\Models\User;
use App\Notifications\AdHocMessageNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    config(['telegram.chats.welcome' => 'welcome-chat']);
    Notification::fake();
});

function birthdayListMember(string $name, string $birthDate): User
{
    return User::factory()->create(['name' => $name, 'birth_date' => $birthDate]);
}

function sentBirthdayList(): string
{
    $text = null;
    Notification::assertSentOnDemand(
        AdHocMessageNotification::class,
        function (AdHocMessageNotification $notification, array $channels, AnonymousNotifiable $notifiable) use (&$text) {
            $text = $notification->toTelegram($notifiable)->text;

            return $notifiable->routeNotificationFor('telegram') === 'welcome-chat';
        },
    );

    return (string) $text;
}

it('lists only today in the daily run', function () {
    test()->travelTo(Carbon::parse('2026-06-10 09:00:00'));
    birthdayListMember('Сьогоднішній', '1990-06-10');
    birthdayListMember('Завтрашній', '1990-06-11');

    $this->artisan('tg:sending-list-of-birthdays', ['nextDays' => 0])->assertSuccessful();

    expect(sentBirthdayList())
        ->toContain('Сьогодні день народження у 1 іменинників')
        ->toContain('Сьогоднішній')
        ->not->toContain('Завтрашній');
});

it('lists this Sunday and the whole next week in the weekly run', function () {
    test()->travelTo(Carbon::parse('2026-06-14 15:00:00')); // Sunday
    birthdayListMember('Ця неділя', '1990-06-14');
    birthdayListMember('Наступна неділя', '1990-06-21');
    birthdayListMember('Понеділок через тиждень', '1990-06-22');

    $this->artisan('tg:sending-list-of-birthdays', ['nextDays' => 8])->assertSuccessful();

    expect(sentBirthdayList())
        ->toContain('Наступного тижня маємо 2 іменинників')
        ->toContain('Ця неділя')
        ->toContain('Наступна неділя')
        ->not->toContain('Понеділок через тиждень');
});

it('includes early January birthdays in the weekly run at the end of December', function () {
    test()->travelTo(Carbon::parse('2026-12-28 15:00:00'));
    birthdayListMember('Січневий', '1990-01-02');
    birthdayListMember('Грудневий', '1990-12-30');

    $this->artisan('tg:sending-list-of-birthdays', ['nextDays' => 8])->assertSuccessful();

    $text = sentBirthdayList();

    expect($text)->toContain('Наступного тижня маємо 2 іменинників')
        ->and(mb_strpos($text, 'Грудневий'))->toBeLessThan(mb_strpos($text, 'Січневий'));
});
