<?php

namespace App\Services\Digest;

use App\Enum\EnumTelegramEvents;
use App\Enum\EnumTelegramLoggerDirection;
use App\Models\TelegramMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The digest's source messages: one "digest day" runs from the previous send time to this one
 * (22:00 → 22:00), so messages written after the digest is posted go into the next one.
 */
class DigestMessageQuery
{
    /** When the digest is sent (routes/console.php) and where one digest day ends. */
    public const SEND_AT = '22:00';

    /**
     * Incoming messages that carry content (text, caption or media), oldest first.
     *
     * @param  array<int, string>|null  $chatIds  Read these chats instead of the configured ones (preview only).
     * @return Collection<int, TelegramMessage>
     */
    public function forDate(CarbonInterface $date, ?array $chatIds = null): Collection
    {
        $chatIds = array_values(array_filter($chatIds ?? EnumTelegramEvents::DAILY_DIGEST_COLLECT->getIds()));

        if ($chatIds === []) {
            return collect();
        }

        $end = $date->copy()->setTimeFromTimeString(self::SEND_AT);

        return TelegramMessage::query()
            ->where('direction', EnumTelegramLoggerDirection::IN->value)
            ->whereIn('chat_id', $chatIds)
            ->where('created_at', '>=', $end->copy()->subDay())
            ->where('created_at', '<', $end)
            ->orderBy('id')
            ->get(['id', 'text', 'raw', 'chat_id', 'message_id'])
            ->filter(fn (TelegramMessage $message): bool => self::content($message) !== '')
            ->values();
    }

    /**
     * Message text; photo/video captions live only in the raw payload, not in the `text` column.
     */
    public static function content(TelegramMessage $message): string
    {
        $raw = data_get($message->raw, 'message', []);

        $media = match (true) {
            isset($raw['photo']) => '[фото]',
            isset($raw['video']) => '[відео]',
            isset($raw['poll']) => '[опитування: '.data_get($raw, 'poll.question').']',
            default => '',
        };

        return trim($media.' '.($message->text ?? $raw['caption'] ?? ''));
    }

    /**
     * "@username", or the display name for members without one.
     */
    public static function author(mixed $from): ?string
    {
        if ($username = data_get($from, 'username')) {
            return '@'.$username;
        }

        return trim(data_get($from, 'first_name').' '.data_get($from, 'last_name')) ?: null;
    }
}
