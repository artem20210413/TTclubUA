<?php

namespace App\Notifications;

use App\Enum\EnumTypeMedia;
use App\Models\Registration;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Support\TelegramMessagePayload;
use App\Services\Telegram\TelegramBotHelpers;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class RegistrationNotification extends Notification
{
    private const FREE_TEXT_LIMIT = 50;

    public function __construct(private readonly Registration $registration) {}

    public function via(mixed $notifiable): array
    {
        return [TelegramChannel::class];
    }

    public function toTelegram(mixed $notifiable): TelegramMessagePayload
    {
        $text = $this->generationText();

        $profileImage = $this->registration->getFirstMediaUrl(EnumTypeMedia::PROFILE_PICTURE->value);
        $imageUrls = $this->registration->getMedia(EnumTypeMedia::PHOTO_COLLECTION->value)
            ->map(fn ($media) => $media->getUrl())
            ->toArray();

        if ($profileImage) {
            $imageUrls[] = $profileImage;
        }

        if (empty($imageUrls)) {
            return new TelegramMessagePayload(text: $text);
        }

        return new TelegramMessagePayload(text: $text, mediaGroup: $imageUrls);
    }

    private function generationText(): string
    {
        $data = $this->registration->getJson();

        $cities = collect($data->cities_model ?? [])
            ->map(fn ($city) => "{$city->name} ({$city->country})")
            ->implode(', ');

        $nickname = ltrim((string) ($data->telegram_nickname ?? ''), '@');

        $header = TelegramBotHelpers::renderTemplate('registration.header', [
            '{name}' => TelegramBotHelpers::fieldValue($data->name ?? null),
            '{created_at}' => $this->registration->created_at->format('d.m.Y H:i'),
        ]);

        // Вільний текст обрізаний: з фото текст іде підписом до альбому, а підпис — до 1024 символів.
        $user = TelegramBotHelpers::renderTemplate('registration.user', [
            '{phone}' => TelegramBotHelpers::fieldValue($data->phone ?? null),
            '{telegram_nickname}' => $nickname === '' ? '—' : '@'.TelegramBotHelpers::fieldValue($nickname),
            '{instagram_nickname}' => TelegramBotHelpers::fieldValue($data->instagram_nickname ?? null),
            '{cities}' => TelegramBotHelpers::fieldValue($cities),
            '{birth_date}' => $this->date($data->birth_date ?? null),
            '{mail_address}' => TelegramBotHelpers::fieldValue($data->mail_address ?? null),
            '{occupation_description}' => TelegramBotHelpers::fieldValue($data->occupation_description ?? null, self::FREE_TEXT_LIMIT),
            '{why_tt}' => TelegramBotHelpers::fieldValue($data->why_tt ?? null, self::FREE_TEXT_LIMIT, __('telegram.registration.empty_answer')),
        ]);

        $car = $data->car ?? null;
        $cars = $car
            ? TelegramBotHelpers::renderTemplate('registration.car', [
                '{model}' => TelegramBotHelpers::fieldValue(data_get($car, 'model.name')),
                '{gene}' => TelegramBotHelpers::fieldValue(data_get($car, 'gene.name')),
                '{color}' => TelegramBotHelpers::fieldValue(data_get($car, 'color.name')),
                '{license_plate}' => TelegramBotHelpers::fieldValue(data_get($car, 'license_plate')),
                '{personalized_license_plate}' => TelegramBotHelpers::fieldValue(data_get($car, 'personalized_license_plate')),
            ])
            : TelegramBotHelpers::renderTemplate('registration.without_car', [], 'Немає Audi TT.');

        return $header.$user."\n".rtrim($cars)."\n\n".__('telegram.registration.password_hint');
    }

    private function date(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return '—';
        }

        try {
            return Carbon::parse($raw)->format('d.m.Y');
        } catch (\Throwable) {
            return TelegramBotHelpers::fieldValue($raw);
        }
    }
}
