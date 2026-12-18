<?php

namespace App\Notifications;

use App\Models\Car;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Support\TelegramMessagePayload;
use App\Services\Telegram\TelegramBotHelpers;
use Carbon\Carbon;
use Illuminate\Notifications\Notification;

/**
 * Текст досьє учасника з його поточного профілю — для адміна, який запросив досьє
 * (фото надсилає окремо MemberDossierSender). Збій відправки прокидається викликачу,
 * щоб адмін побачив помилку.
 */
class MemberDossierNotification extends Notification
{
    /**
     * Вільні відповіді довші за це обрізаються, щоб досьє вміщалось в одне повідомлення Telegram (4096).
     * Форма заявки й так дозволяє «чому саме Audi TT» до 500 символів, рід діяльності — до 100.
     */
    private const FREE_TEXT_LIMIT = 500;

    public function __construct(private readonly User $member) {}

    public function via(mixed $notifiable): array
    {
        return [TelegramChannel::class];
    }

    public function toTelegram(mixed $notifiable): TelegramMessagePayload
    {
        return new TelegramMessagePayload(text: $this->text(), throwOnFailure: true);
    }

    private function text(): string
    {
        $member = $this->member;

        $header = TelegramBotHelpers::renderTemplate('member_dossier.header', [
            '{name}' => TelegramBotHelpers::fieldValue($member->name),
            '{id}' => (string) $member->id,
            '{status}' => __($member->active ? 'telegram.member_dossier.status_active' : 'telegram.member_dossier.status_inactive'),
            '{created_at}' => $this->date($member->created_at),
        ]);

        $cities = $member->cities
            ->map(fn ($city) => "{$city->name} ({$city->country})")
            ->implode(', ');

        $nickname = ltrim((string) $member->telegram_nickname, '@');

        $profile = TelegramBotHelpers::renderTemplate('member_dossier.user', [
            '{phone}' => TelegramBotHelpers::fieldValue($member->phone),
            '{cities}' => TelegramBotHelpers::fieldValue($cities),
            '{birth_date}' => $this->date($member->birth_date),
            '{telegram_nickname}' => $nickname === '' ? '—' : '@'.TelegramBotHelpers::fieldValue($nickname),
            '{instagram_nickname}' => TelegramBotHelpers::fieldValue($member->instagram_nickname),
            '{occupation_description}' => TelegramBotHelpers::fieldValue($member->occupation_description, self::FREE_TEXT_LIMIT),
            '{mail_address}' => TelegramBotHelpers::fieldValue($member->mail_address, self::FREE_TEXT_LIMIT),
            '{why_tt}' => TelegramBotHelpers::fieldValue($member->why_tt, self::FREE_TEXT_LIMIT, __('telegram.member_dossier.empty_answer')),
        ]);

        $cars = $member->cars->isEmpty()
            ? __('telegram.member_dossier.without_car')
            : $member->cars->map(fn (Car $car) => $this->car($car))->implode("\n");

        return $header.$profile."\n".$cars;
    }

    private function car(Car $car): string
    {
        return TelegramBotHelpers::renderTemplate('member_dossier.car', [
            '{model}' => TelegramBotHelpers::fieldValue($car->model?->name),
            '{gene}' => TelegramBotHelpers::fieldValue($car->gene?->name),
            '{inactive}' => $car->active ? '' : __('telegram.member_dossier.car_inactive'),
            '{color}' => TelegramBotHelpers::fieldValue($car->color?->name),
            '{license_plate}' => TelegramBotHelpers::fieldValue($car->license_plate),
            '{personalized_license_plate}' => TelegramBotHelpers::fieldValue($car->personalized_license_plate),
        ]);
    }

    private function date(mixed $date): string
    {
        return $date ? Carbon::parse($date)->format('d.m.Y') : '—';
    }
}
