<?php

namespace App\Listeners;

use App\Notifications\RegistrationDecisionNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;

/**
 * Stores where the decision buttons of an application were posted, so a decision made in the app
 * can later edit that message (RegistrationController::updateDecisionMessage).
 *
 * TelegramChannel returns the Telegram response, and Laravel passes it to NotificationSent.
 */
class RememberRegistrationDecisionMessage
{
    public function handle(NotificationSent $event): void
    {
        $notification = $event->notification;

        if (! $notification instanceof RegistrationDecisionNotification || $notification->isEdit()) {
            return;
        }

        $chatId = data_get($event->response, 'chat.id');
        $messageId = data_get($event->response, 'message_id');

        if ($chatId === null || $messageId === null) {
            return;
        }

        $registration = $notification->registration;

        // Runs inside Notification::send(): a failure here must not reach the public form, which
        // has already saved the application and sent the dossier.
        try {
            $registration->telegram_chat_id = (int) $chatId;
            $registration->telegram_message_id = (int) $messageId;
            $registration->saveQuietly();
        } catch (\Throwable $e) {
            Log::error('Не вдалося зберегти повідомлення з кнопками заявки: '.$e->getMessage(), [
                'registration_id' => $registration->id,
            ]);
        }
    }
}
