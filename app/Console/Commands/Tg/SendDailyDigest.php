<?php

namespace App\Console\Commands\Tg;

use App\Jobs\SendDailyDigestJob;
use App\Services\Digest\Contracts\DigestSummarizer;
use App\Services\Digest\DailyDigestCollector;
use App\Services\Digest\DailyDigestComposer;
use App\Services\Digest\DailyDigestStatsProvider;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class SendDailyDigest extends Command
{
    protected $signature = 'tg:send-daily-digest {date? : Target day YYYY-MM-DD (default: today)}
        {--sync : Run inline instead of dispatching to the queue}
        {--preview : Only print the digest: nothing is sent or saved}
        {--model= : With --preview: try this Gemini model, without the fallback}';

    protected $description = 'Generate and send the daily AI chat digest to the main chat';

    public function handle(): int
    {
        $date = $this->argument('date') ?: null;

        if ($this->option('preview')) {
            return $this->preview($date);
        }

        if ($this->option('sync')) {
            SendDailyDigestJob::dispatchSync($date);
        } else {
            SendDailyDigestJob::dispatch($date);
        }

        $this->info('Daily digest job dispatched'.($date ? " for {$date}" : '').'.');

        return self::SUCCESS;
    }

    private function preview(?string $date): int
    {
        if ($model = $this->option('model')) {
            config([
                'services.gemini.digest.primary.model' => $model,
                'services.gemini.digest.fallback.model' => null,
            ]);
        }

        $day = $date ? CarbonImmutable::parse($date) : CarbonImmutable::today();

        // Reads the club chat even locally, where DAILY_DIGEST_COLLECT points to the test chat; nothing is sent.
        $chats = [(string) config('telegram.chats.tt_club_ua')];

        $summary = app(DigestSummarizer::class)->summarize(app(DailyDigestCollector::class)->forDate($day, $chats));
        $stats = app(DailyDigestStatsProvider::class)->forDate($day, $chats);

        $this->line(app(DailyDigestComposer::class)->compose($summary, $stats['text']));

        return self::SUCCESS;
    }
}
