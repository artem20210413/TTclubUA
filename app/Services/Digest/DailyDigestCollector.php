<?php

namespace App\Services\Digest;

use App\Models\TelegramMessage;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Turns a digest day's chat messages into compact lines for the summarizer:
 * "#id HH:MM author ↩#replied_id: text" (FR-011).
 */
class DailyDigestCollector
{
    /** Safety cap; the busiest day so far had about 800 messages. The newest ones are kept. */
    private const MAX_MESSAGES = 2000;

    private const MAX_MESSAGE_LENGTH = 700;

    private const MAX_QUOTE_LENGTH = 120;

    public function __construct(private readonly DigestMessageQuery $query) {}

    /**
     * @param  array<int, string>|null  $chatIds
     * @return array<int, array{line: string, link: string|null}> Keyed by Telegram message id.
     */
    public function forDate(CarbonInterface $date, ?array $chatIds = null): array
    {
        $result = [];

        foreach ($this->query->forDate($date, $chatIds)->take(-self::MAX_MESSAGES) as $message) {
            // Older rows have no message_id column value, so fall back to the raw payload.
            $id = (int) ($message->message_id ?: data_get($message->raw, 'message.message_id'));

            $result[$id] = [
                'line' => $this->line($id, $message, $result),
                'link' => $this->messageLink((string) $message->chat_id, $id),
            ];
        }

        return $result;
    }

    /**
     * @param  array<int, mixed>  $known  Messages already in the list: a reply to one of them needs no quote.
     */
    private function line(int $id, TelegramMessage $message, array $known): string
    {
        $raw = data_get($message->raw, 'message', []);

        $head = array_filter([
            "#{$id}",
            isset($raw['date']) ? Carbon::createFromTimestamp($raw['date'], config('app.timezone'))->format('H:i') : null,
            DigestMessageQuery::author($raw['from'] ?? null),
            $this->reply($raw['reply_to_message'] ?? null, $known),
        ]);

        return implode(' ', $head).': '.$this->oneLine(DigestMessageQuery::content($message), self::MAX_MESSAGE_LENGTH);
    }

    private function reply(?array $reply, array $known): ?string
    {
        if ($reply === null) {
            return null;
        }

        $id = $reply['message_id'] ?? null;

        if ($id !== null && isset($known[$id])) {
            return "↩#{$id}";
        }

        $quote = $this->oneLine($reply['text'] ?? $reply['caption'] ?? '[медіа]', self::MAX_QUOTE_LENGTH);

        return trim('↩ '.DigestMessageQuery::author($reply['from'] ?? null))." «{$quote}»";
    }

    /** One message = one line, so chat text cannot imitate another message. */
    private function oneLine(string $text, int $max): string
    {
        return mb_substr((string) preg_replace('/\s+/u', ' ', $text), 0, $max);
    }

    /**
     * Deep link to a supergroup message (t.me/c/<internal>/<id>); only -100… chats can be linked this way.
     */
    private function messageLink(string $chatId, int $messageId): ?string
    {
        if ($messageId === 0 || ! str_starts_with($chatId, '-100')) {
            return null;
        }

        return 'https://t.me/c/'.substr($chatId, 4).'/'.$messageId;
    }
}
