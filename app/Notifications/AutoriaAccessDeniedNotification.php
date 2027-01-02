<?php

namespace App\Notifications;

use App\Enum\EnumAutoriaRejection;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Support\TelegramMessagePayload;
use App\Services\Telegram\TelegramBotHelpers;
use Illuminate\Notifications\Notification;

/**
 * Tells the system-errors chat that AUTO.RIA rejects the car sync with 403, why (API key or
 * package) and what to do, with a button to the cabinet page that fixes it (FR-003, FR-004, FR-008).
 */
class AutoriaAccessDeniedNotification extends Notification
{
    public function __construct(private readonly EnumAutoriaRejection $reason) {}

    public function via(mixed $notifiable): array
    {
        return [TelegramChannel::class];
    }

    public function toTelegram(mixed $notifiable): TelegramMessagePayload
    {
        $template = 'autoria_access_denied.'.$this->reason->value;

        return new TelegramMessagePayload(
            text: TelegramBotHelpers::renderTemplate($template.'.message'),
            buttons: [__('telegram.'.$template.'.button') => $this->reason->cabinetUrl()],
            disableWebPagePreview: true,
        );
    }
}
