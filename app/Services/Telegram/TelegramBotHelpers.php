<?php

namespace App\Services\Telegram;

use App\Models\User;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

class TelegramBotHelpers
{
    /**
     * Resolves a Telegram message template by translation key path and substitutes {token} placeholders.
     * Falls back to $default when the translation key is not found, matching the pre-refactor
     * config('telegram.messages.<key>', $default) behavior.
     */
    public static function renderTemplate(string $key, array $replacements = [], string $default = '---'): string
    {
        $template = Lang::has('telegram.'.$key) ? __('telegram.'.$key) : $default;

        // strtr: одна підстановка; значення, що містить «{плейсхолдер}», не підставляється вдруге.
        return strtr($template, $replacements);
    }

    /**
     * Значення поля для HTML-повідомлення: порожнє → $empty; інакше обрізане до $limit символів
     * (якщо задано) і HTML-екрановане, щоб текст учасника не ламав розмітку.
     */
    public static function fieldValue(mixed $raw, ?int $limit = null, string $empty = '—'): string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return $empty;
        }

        $value = $limit ? Str::limit((string) $raw, $limit, '…') : (string) $raw;

        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function MentionPerson(?User $user): string
    {
        $name = $user?->telegram_nickname ?? $user?->name;

        return "<a href='tg://user?id={$user?->telegram_id}'>$name</a>"; // Упоминание
    }

    public static function LinkToPerson(?User $user): string
    {
        return "<a href='https://t.me/{$user?->telegram_nickname}'>$user?->name</a>";
    }

    public static function TryMentionPerson(?User $user): string
    {
        if ($user?->telegram_id) {
            return self::MentionPerson($user);
        }

        if ($user?->telegram_nickname) {
            return self::LinkToPerson($user);
        }

        return $user?->name;
    }
}
