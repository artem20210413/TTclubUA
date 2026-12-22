<?php

namespace App\Jobs;

use App\Enum\EnumTelegramEvents;
use App\Enum\NotificationsPushType;
use App\Factories\NotificationFactory;
use App\Models\Event;
use App\Models\Notification as AppNotification;
use App\Models\User;
use App\Notifications\AdHocMessageNotification;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use App\Services\Events\EventPushWindow;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Announces a new TT Club meeting to every active member except its organiser (specs/015-event-attend, FR-010).
 *
 * Retry-safe: members who already have the announcement (a notification with this event_id and
 * kind new_event) are skipped, so a retry after a partial run only completes the rest.
 */
class SendNewEventPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60; // below the queue's retry_after (90 s), so a slow run is not picked up twice

    public function __construct(public readonly int $eventId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(): void
    {
        $event = Event::query()->with('eventType')->find($this->eventId);

        if (! $event || ! $event->isOpenForAttendance() || ! config('events.new_event_enabled')) {
            return;
        }

        // A night announcement would reach phones at 08:00; not at all if the meeting starts before that (FR-012).
        $deliverAt = EventPushWindow::deliveryTime();
        if ($deliverAt->gte($event->event_date)) {
            return;
        }

        $alreadyNotified = AppNotification::query()
            ->where('type', NotificationsPushType::EVENT)
            ->where('data->event_id', $event->id)
            ->where('data->kind', 'new_event')
            ->pluck('user_id');

        User::query()
            ->where('active', 1)
            ->when($event->user_id, fn ($query) => $query->where('id', '!=', $event->user_id))
            ->whereNotIn('id', $alreadyNotified)
            ->chunkById(100, function (Collection $users) use ($event, $deliverAt) {
                foreach ($users as $user) {
                    AppNotification::query()->create(NotificationFactory::eventCreated($event, $user->id, $deliverAt));
                }
            });
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendNewEventPushJob failed: '.$e->getMessage(), ['event_id' => $this->eventId]);

        $this->notifySystemError("Анонс нової зустрічі #{$this->eventId} не надіслано повністю: ".$e->getMessage());
    }

    private function notifySystemError(string $message): void
    {
        try {
            Notification::send(
                TelegramRecipients::routes(EnumTelegramEvents::SYSTEM_ERRORS->getIds()),
                new AdHocMessageNotification(new TelegramMessagePayload(text: '⚠️ '.htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))),
            );
        } catch (\Throwable $e) {
            Log::error('Не вдалося сповістити чат системних помилок: '.$e->getMessage());
        }
    }
}
