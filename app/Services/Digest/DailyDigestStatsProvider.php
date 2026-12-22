<?php

namespace App\Services\Digest;

use Carbon\CarbonInterface;

/**
 * Computes lightweight activity stats for the day: total messages and the most
 * active participants, formatted as a compact block for the digest.
 */
class DailyDigestStatsProvider
{
    private const TOP_LIMIT = 3;

    public function __construct(private readonly DigestMessageQuery $query) {}

    /**
     * @param  array<int, string>|null  $chatIds
     * @return array{total: int, top: array<string, int>, text: string}
     */
    public function forDate(CarbonInterface $date, ?array $chatIds = null): array
    {
        $empty = ['total' => 0, 'top' => [], 'text' => ''];

        $rows = $this->query->forDate($date, $chatIds);

        $total = $rows->count();

        if ($total === 0) {
            return $empty;
        }

        $counts = [];
        foreach ($rows as $row) {
            $author = DigestMessageQuery::author(data_get($row->raw, 'message.from'));
            if ($author !== null) {
                $counts[$author] = ($counts[$author] ?? 0) + 1;
            }
        }

        arsort($counts);
        $top = array_slice($counts, 0, self::TOP_LIMIT, true);

        $lines = ["📊 Повідомлень за день: {$total}"];

        if (! empty($top)) {
            $topText = collect($top)
                ->map(fn (int $count, string $name): string => "{$name} ({$count})")
                ->implode(', ');
            $lines[] = "🔥 Топ активних: {$topText}";
        }

        return ['total' => $total, 'top' => $top, 'text' => implode("\n", $lines)];
    }
}
