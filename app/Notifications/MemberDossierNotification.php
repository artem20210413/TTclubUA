<?php

namespace App\Notifications;

use App\Models\Car;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Support\TelegramMessagePayload;
use App\Services\Telegram\TelegramBotHelpers;
use Carbon\Carbon;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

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
            '{name}' => $this->value($member->name),
            '{id}' => (string) $member->id,
            '{status}' => __($member->active ? 'telegram.member_dossier.status_active' : 'telegram.member_dossier.status_inactive'),
            '{created_at}' => $this->date($member->created_at),
        ]);

        $cities = $member->cities
            ->map(fn ($city) => "{$city->name} ({$city->country})")
            ->implode(', ');

        $nickname = ltrim((string) $member->telegram_nickname, '@');

        $profile = TelegramBotHelpers::renderTemplate('member_dossier.user', [
            '{phone}' => $this->value($member->phone),
            '{cities}' => $this->value($cities),
            '{birth_date}' => $this->date($member->birth_date),
            '{telegram_nickname}' => $nickname === '' ? '—' : '@'.$this->value($nickname),
            '{instagram_nickname}' => $this->value($member->instagram_nickname),
            '{occupation_description}' => $this->value($member->occupation_description, self::FREE_TEXT_LIMIT),
            '{mail_address}' => $this->value($member->mail_address, self::FREE_TEXT_LIMIT),
            '{why_tt}' => $this->value($member->why_tt, self::FREE_TEXT_LIMIT, __('telegram.member_dossier.empty_answer')),
        ]);

        $cars = $member->cars->isEmpty()
            ? __('telegram.member_dossier.without_car')
            : $member->cars->map(fn (Car $car) => $this->car($car))->implode("\n");

        return $header.$profile."\n".$cars;
    }

    private function car(Car $car): string
    {
        return TelegramBotHelpers::renderTemplate('member_dossier.car', [
            '{model}' => $this->value($car->model?->name),
            '{gene}' => $this->value($car->gene?->name),
            '{inactive}' => $car->active ? '' : __('telegram.member_dossier.car_inactive'),
            '{color}' => $this->value($car->color?->name),
            '{license_plate}' => $this->value($car->license_plate),
            '{personalized_license_plate}' => $this->value($car->personalized_license_plate),
        ]);
    }

    /** Порожнє → $empty («—»); інакше обрізане (за потреби) і HTML-екрановане значення. */
    private function value(?string $raw, ?int $limit = null, string $empty = '—'): string
    {
        if ($raw === null || trim($raw) === '') {
            return $empty;
        }

        $value = $limit ? Str::limit($raw, $limit, '…') : $raw;

        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function date(mixed $date): string
    {
        return $date ? Carbon::parse($date)->format('d.m.Y') : '—';
    }
}
