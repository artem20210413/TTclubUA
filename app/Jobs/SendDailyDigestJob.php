<?php

namespace App\Jobs;

use App\Enum\EnumTelegramEvents;
use App\Models\DailyDigest;
use App\Notifications\AdHocMessageNotification;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use App\Services\Digest\BirthdayGreetingProvider;
use App\Services\Digest\Contracts\DigestSummarizer;
use App\Services\Digest\DailyDigestCollector;
use App\Services\Digest\DailyDigestComposer;
use App\Services\Digest\DailyDigestStatsProvider;
use App\Services\Gemini\Prompt\Prompt;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Generates and delivers the once-per-day digest to the main chat.
 * Idempotent per calendar day (unique daily_digests.digest_date) and retried
 * after 5/10/30 minutes; on exhausted retries falls back to greetings only (FR-008).
 */
class SendDailyDigestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public int $timeout = 300;

    private CarbonImmutable $date;

    public function __construct(?string $date = null)
    {
        $this->date = $date ? CarbonImmutable::parse($date) : CarbonImmutable::today();
    }

    /**
     * The queue's retry_after (90 s) is shorter than a slow AI answer, so a second worker could take
     * the same job while the first still runs and post the digest twice.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->date->toDateString()))
                ->releaseAfter($this->timeout)
                ->expireAfter($this->timeout + 30),
        ];
    }

    /**
     * Retry after 5, 10, 30 minutes (FR-008).
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [300, 600, 1800];
    }

    public function handle(
        DailyDigestCollector $collector,
        DigestSummarizer $summarizer,
        BirthdayGreetingProvider $greetings,
        DailyDigestStatsProvider $stats,
        DailyDigestComposer $composer,
    ): void {
        $digest = $this->claimDigest();

        if ($digest === null) {
            return; // already delivered/greetings_only for this day (idempotency)
        }

        $messages = $collector->forDate($this->date);
        $statsData = $stats->forDate($this->date);
        $greetingText = $greetings->forDate($this->date);
        $birthdayCount = $greetings->membersForDate($this->date)->count();

        $summary = $summarizer->summarize($messages); // may throw → job retries

        $message = $composer->compose($summary, $statsData['text'], $greetingText);

        $this->send($message, pin: true);

        // The message is already out — finalize the row so a failing metadata write
        // cannot trigger a retry that re-sends the digest (idempotency, FR-007).
        try {
            $digest->update([
                'status' => DailyDigest::STATUS_DELIVERED,
                'message' => $message,
                'prompt' => $messages !== [] ? Prompt::dailyDigestInstructions()."\n\n".Prompt::buildDailyDigestInput(array_column($messages, 'line')) : null,
                'source_message_count' => count($messages),
                'total_messages' => $statsData['total'],
                'top_active' => $statsData['top'],
                'birthday_user_count' => $birthdayCount,
                'delivered_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Daily digest sent but metadata update failed: '.$e->getMessage());
            // Minimal finalize (status column always exists) to prevent a re-send on retry.
            DailyDigest::whereKey($digest->getKey())->update([
                'status' => DailyDigest::STATUS_DELIVERED,
                'delivered_at' => now(),
            ]);
        }
    }

    /**
     * Claim (or create) today's digest row. Returns null when it is already finalized.
     */
    private function claimDigest(): ?DailyDigest
    {
        $digest = DailyDigest::firstOrCreate(
            ['digest_date' => $this->date->toDateString()],
            ['status' => DailyDigest::STATUS_PENDING],
        );

        return $digest->isFinalized() ? null : $digest;
    }

    /**
     * When $pin is true, TelegramChannel dispatches PinTelegramMessageJob for the sent message
     * (pinned for 24 hours) — opt-in per notification, no change to how other notifications send.
     */
    private function send(string $message, bool $pin = false): void
    {
        Notification::send(
            TelegramRecipients::routes(EnumTelegramEvents::DAILY_DIGEST->getIds()),
            new AdHocMessageNotification(new TelegramMessagePayload(
                text: $message,
                pin: $pin,
                pinUntil: $pin ? now()->addHours(24) : null,
            )),
        );
    }

    /**
     * After all retries are exhausted: send birthday greetings only when any exist,
     * otherwise mark the day failed. Never double-post (FR-008).
     */
    public function failed(\Throwable $e): void
    {
        Log::error('SendDailyDigestJob failed: '.$e->getMessage(), ['date' => $this->date->toDateString()]);

        $digest = DailyDigest::firstOrCreate(
            ['digest_date' => $this->date->toDateString()],
            ['status' => DailyDigest::STATUS_PENDING],
        );

        if ($digest->isFinalized()) {
            return;
        }

        $greetings = app(BirthdayGreetingProvider::class);
        $members = $greetings->membersForDate($this->date);

        if ($members->isEmpty()) {
            $this->notifySystemError('Щоденний дайджест не надіслано (усі спроби вичерпано): '.$e->getMessage());
            $digest->update(['status' => DailyDigest::STATUS_FAILED]);

            return;
        }

        $message = $greetings->forDate($this->date); // greetings only, no summary block

        try {
            $this->send($message);
            $digest->update([
                'status' => DailyDigest::STATUS_GREETINGS_ONLY,
                'message' => $message,
                'birthday_user_count' => $members->count(),
                'delivered_at' => now(),
            ]);
        } catch (\Throwable $sendError) {
            Log::error('SendDailyDigestJob greetings-only fallback failed: '.$sendError->getMessage());
            $this->notifySystemError('Не вдалося надіслати щоденний дайджест (усі спроби вичерпано): '.$sendError->getMessage());
            $digest->update(['status' => DailyDigest::STATUS_FAILED]);
        }
    }

    /**
     * Best-effort alert to the system-errors chat; must never itself throw and break the caller.
     */
    private function notifySystemError(string $message): void
    {
        try {
            Notification::send(
                TelegramRecipients::routes(EnumTelegramEvents::SYSTEM_ERRORS->getIds()),
                new AdHocMessageNotification(new TelegramMessagePayload(text: '⚠️ '.$message)),
            );
        } catch (\Throwable $e) {
            Log::error('Не вдалося сповістити чат системних помилок: '.$e->getMessage());
        }
    }
}
