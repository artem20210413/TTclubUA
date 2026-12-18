<?php

namespace App\Services\Telegram\Sand;

use App\Enum\EnumTelegramEvents;
use App\Models\Registration;
use App\Notifications\RegistrationDecisionNotification;
use App\Notifications\RegistrationNotification;
use App\Notifications\Support\TelegramRecipients;
use Illuminate\Support\Facades\Notification;

class RegistrationSandToTo
{
    public static function send(Registration $registration): void
    {
        $chatIds = EnumTelegramEvents::REGISTRATION->getIds();

        Notification::send(
            TelegramRecipients::routes($chatIds),
            new RegistrationNotification($registration)
        );

        // Кнопки «Прийняти / Відхилити» — окремим повідомленням: до альбому з фото Telegram кнопок
        // не чіпляє. Окремий виклик, тож невдале досьє не заважає надіслати кнопки.
        Notification::send(
            TelegramRecipients::routes($chatIds),
            new RegistrationDecisionNotification($registration)
        );
    }

    /**
     * Shows a decision made in the app on the application's message with the buttons.
     * TelegramChannel swallows Telegram errors (log + system-errors alert), so this never changes
     * the caller's response. Applications sent before the buttons existed have no stored message.
     */
    public static function updateDecision(Registration $registration, string $statusLine, bool $withButtons): void
    {
        if (! $registration->telegram_chat_id || ! $registration->telegram_message_id) {
            return;
        }

        Notification::send(
            TelegramRecipients::routes(EnumTelegramEvents::CUSTOM->getIds(chantIds: [$registration->telegram_chat_id])),
            new RegistrationDecisionNotification(
                $registration,
                $statusLine,
                $withButtons,
                $registration->telegram_message_id,
            ),
        );
    }
}
