<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Log;
use Telegram\Bot\Api;

/**
 * Рядок «Було N → стало M» для службових сповіщень про вступ і вихід із чату.
 * Api викликається напряму, бо це запит даних, а не відправка повідомлення.
 */
class ChatMemberCountLine
{
    public function __construct(private readonly Api $telegram) {}

    /**
     * Telegram віддає лише поточну кількість (разом із ботами), тож «було» рахуємо від неї.
     * Ніколи не кидає виняток: без відповіді Telegram сповіщення йде без цього рядка.
     *
     * @param  int  $change  на скільки змінилася кількість: +1 — вступив один, -1 — вийшов один
     */
    public function render(string|int|null $chatId, int $change): string
    {
        if (! $chatId || $change === 0) {
            return '';
        }

        try {
            $after = $this->telegram->getChatMemberCount(['chat_id' => $chatId]);
        } catch (\Throwable $e) {
            Log::warning('Не вдалося отримати кількість учасників чату: '.$e->getMessage(), ['chat_id' => $chatId]);

            return '';
        }

        return "\n".TelegramBotHelpers::renderTemplate('member_count_log', [
            '{before}' => $after - $change,
            '{after}' => $after,
        ]);
    }
}
