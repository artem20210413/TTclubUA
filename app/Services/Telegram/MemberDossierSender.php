<?php

namespace App\Services\Telegram;

use App\Enum\EnumTelegramEvents;
use App\Enum\EnumTypeMedia;
use App\Http\Controllers\Api\ApiException;
use App\Models\Car;
use App\Models\User;
use App\Notifications\AdHocMessageNotification;
use App\Notifications\MemberDossierNotification;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Notification;
use Telegram\Bot\Exceptions\TelegramSDKException;

/**
 * Надсилає актуальне досьє учасника в особистий чат адміна, який його запросив:
 * спершу текст, потім фото (аватар + фото активних авто).
 *
 * Збій Telegram стає ApiException з кодом для застосунку (контракт:
 * specs/012-resend-dossier-tg/contracts/resend-dossier-api.md): 1 — немає прив'язаного Telegram,
 * 2 — бот не може написати адміну, 3 — досьє не надіслано, 4 — текст надіслано, фото ні.
 */
class MemberDossierSender
{
    /** Telegram приймає в альбомі не більше 10 фото. */
    private const MAX_PHOTOS = 10;

    private const NOT_SENT = 'Не вдалося надіслати досьє в Telegram. Спробуйте пізніше.';

    /**
     * @throws ApiException
     */
    public static function send(User $member, User $admin): void
    {
        if (! $admin->telegram_id) {
            throw new ApiException('У вашому профілі не прив\'язано Telegram. Поділіться контактом із ботом клубу й спробуйте ще раз.', 1, 422);
        }

        $routes = TelegramRecipients::routes(
            EnumTelegramEvents::USERS->getIds(new EloquentCollection([$admin]))
        );

        // Порожній маршрут канал мовчки пропускає (напр. локально без тестового чату) — не кажемо «надіслано».
        if ($routes === []) {
            throw new ApiException(self::NOT_SENT, 3, 502);
        }

        $member->load(['cities', 'cars.model', 'cars.gene', 'cars.color', 'cars.media', 'media']);

        try {
            Notification::sendNow($routes, new MemberDossierNotification($member));
        } catch (\Throwable $e) {
            self::reportUnlessTelegram($e);

            throw self::cannotWrite($e)
                ? new ApiException('Бот не може написати вам у Telegram. Відкрийте бота клубу, натисніть «Start» і спробуйте ще раз.', 2, 502)
                : new ApiException(self::NOT_SENT, 3, 502);
        }

        $photos = self::photoPaths($member);

        if ($photos === []) {
            return;
        }

        $payload = count($photos) === 1
            ? new TelegramMessagePayload(photo: $photos[0], throwOnFailure: true)
            : new TelegramMessagePayload(mediaGroup: $photos, throwOnFailure: true);

        try {
            Notification::sendNow($routes, new AdHocMessageNotification($payload));
        } catch (\Throwable $e) {
            self::reportUnlessTelegram($e);

            throw new ApiException('Текст досьє надіслано, але фото надіслати не вдалося.', 4, 502);
        }
    }

    /**
     * Помилки Telegram API канал уже залогував і передав у чат системних помилок; решта
     * (збирання тексту, читання файлу) виникає поза його try — їх треба зареєструвати тут.
     */
    private static function reportUnlessTelegram(\Throwable $e): void
    {
        if (! $e instanceof TelegramSDKException) {
            report($e);
        }
    }

    /**
     * Адмін не запускав бота або заблокував його: Telegram відповідає 403
     * («bot was blocked by the user», «bot can't initiate conversation») або 400 «chat not found».
     */
    private static function cannotWrite(\Throwable $e): bool
    {
        return $e->getCode() === 403 || str_contains(mb_strtolower($e->getMessage()), 'chat not found');
    }

    /**
     * Локальні файли фото (завантажуються в Telegram, а не передаються посиланням):
     * аватар першим, потім фото активних авто; відсутні на диску файли пропускаються.
     *
     * @return string[]
     */
    private static function photoPaths(User $member): array
    {
        $avatar = $member->getFirstMedia(EnumTypeMedia::PROFILE_PICTURE->value);

        $carPhotos = $member->cars
            ->filter(fn (Car $car) => (bool) $car->active)
            ->flatMap(fn (Car $car) => $car->getMedia(EnumTypeMedia::PHOTO_COLLECTION->value));

        return collect([$avatar])
            ->merge($carPhotos)
            ->filter()
            ->map(fn ($media) => $media->getPath())
            ->filter(fn (string $path) => is_file($path) && is_readable($path))
            ->take(self::MAX_PHOTOS)
            ->values()
            ->all();
    }
}
