<?php

namespace App\Notifications;

use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Support\TelegramMessagePayload;
use App\Services\Telegram\TelegramBotHelpers;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Повідомляє користувача, що вхід у його акаунт за паролем тимчасово заблоковано
 * після забагато невдалих спроб (ліміт POST /api/login).
 */
class LoginLockedNotification extends Notification
{
    public function __construct(
        private readonly int $attempts,
        private readonly int $lockoutMinutes,
        private readonly string $platform,
        private readonly ?string $ip,
        private readonly CarbonInterface $time,
    ) {}

    public function via(mixed $notifiable): array
    {
        return [TelegramChannel::class];
    }

    public function toTelegram(mixed $notifiable): TelegramMessagePayload
    {
        return new TelegramMessagePayload(
            text: TelegramBotHelpers::renderTemplate('auth_password_locked', [
                '{attempts}' => $this->attempts,
                '{minutes}' => $this->lockoutMinutes,
                // Платформа й IP приходять із запиту: екрануємо для HTML, платформу ще й обрізаємо.
                '{platform}' => $this->escape(Str::limit($this->platform, LoginSuccessNotification::PLATFORM_MAX_LENGTH)),
                '{ip}' => $this->ip !== null ? $this->escape($this->ip) : __('telegram.auth_ip_unknown'),
                '{time}' => $this->time->timezone(config('app.timezone'))->format('d.m.Y H:i'),
            ], '⚠️ Невдалі спроби входу'),
        );
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
