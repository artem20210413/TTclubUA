<?php

namespace App\Services\Digest;

use App\Services\Digest\Contracts\DigestSummarizer;
use App\Services\Gemini\GeminiService;
use App\Services\Gemini\Prompt\Prompt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * Summarizes the day's messages via Gemini. The model returns JSON items; the text and links
 * are built and checked here. The primary model gets two attempts, then the fallback one;
 * if all fail the exception propagates so the job can retry.
 */
class GeminiDigestSummarizer implements DigestSummarizer
{
    /** Seconds per request: three attempts plus the pause must fit SendDailyDigestJob::$timeout. */
    private const REQUEST_TIMEOUT = 80;

    private const RETRY_PAUSE = 5;

    private const MAX_ITEMS = 10;

    private const MAX_ITEM_LENGTH = 300;

    private const ICONS = [
        'important' => '⚠️',
        'market' => '🏎',
        'meeting' => '📍',
        'tech' => '🔧',
        'question' => '❓',
        'news' => '📰',
        'help' => '🤝',
        'talk' => '💬',
    ];

    public function summarize(array $messages): string
    {
        if ($messages === []) {
            return ''; // no messages at all → composer shows the calm fallback line, no AI call
        }

        $input = Prompt::buildDailyDigestInput(array_column($messages, 'line'));

        return collect($this->items($input))
            ->take(self::MAX_ITEMS)
            ->map(fn (mixed $item): string => $this->renderItem($item, $messages, $input))
            ->filter()
            ->implode("\n\n");
    }

    /**
     * @return array<int, mixed>
     */
    private function items(string $input): array
    {
        $primary = config('services.gemini.digest.primary');
        $fallback = config('services.gemini.digest.fallback');

        $attempts = array_values(array_filter(
            [$primary, $primary, $fallback],
            static fn (array $option): bool => filled($option['model']),
        ));

        $error = new \RuntimeException('No Gemini model is configured for the digest.');

        foreach ($attempts as $i => $option) {
            if ($i > 0) {
                Sleep::for(self::RETRY_PAUSE)->seconds();
            }

            try {
                $json = GeminiService::generateJson(
                    $option['model'],
                    Prompt::dailyDigestInstructions(),
                    $input,
                    $this->schema(),
                    $option['thinking'],
                    self::REQUEST_TIMEOUT,
                );

                if (! is_array($json['items'] ?? null)) {
                    throw new \RuntimeException('Gemini digest response has no items list.');
                }

                return $json['items'];
            } catch (\Throwable $e) {
                Log::warning("Digest: {$option['model']} failed: ".$e->getMessage());
                $error = $e;
            }
        }

        throw $error;
    }

    private function schema(): array
    {
        return [
            'type' => 'OBJECT',
            'properties' => [
                'items' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'category' => ['type' => 'STRING', 'enum' => array_keys(self::ICONS)],
                            'text' => ['type' => 'STRING'],
                            'message_id' => ['type' => 'INTEGER'],
                        ],
                        'required' => ['category', 'text', 'message_id'],
                    ],
                ],
            ],
            'required' => ['items'],
        ];
    }

    /**
     * The model's text is not under our control (chat members can try to steer it): drop its links
     * and unknown mentions, cap the length and escape it. The link comes only from a real message.
     */
    private function renderItem(mixed $item, array $messages, string $input): string
    {
        $text = (string) data_get($item, 'text');
        $text = (string) preg_replace('~(https?://|www\.|t\.me/)\S+~iu', '', str_replace('**', '', $text));
        $text = (string) preg_replace_callback(
            '/@(\w+)/u',
            static fn (array $m): string => preg_match('/'.$m[0].'\b/iu', $input) ? $m[0] : $m[1],
            $text,
        );
        $text = Str::limit(Str::squish($text), self::MAX_ITEM_LENGTH, '…');

        if ($text === '') {
            return '';
        }

        $icon = self::ICONS[data_get($item, 'category')] ?? self::ICONS['talk'];
        $line = $icon.' '.htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link = $messages[(int) data_get($item, 'message_id')]['link'] ?? null;

        return $link ? $line.' <a href="'.$link.'">детальніше</a>' : $line;
    }
}
