<?php

namespace App\Console\Commands;

use App\Factories\NotificationFactory;
use App\Models\EventAttendee;
use App\Models\EventType;
use App\Models\Notification;
use App\Services\Events\EventPushWindow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reminds members who are going to a TT Club meeting 24 and 2 hours before it (specs/015-event-attend, FR-009).
 *
 * - A reminder goes only to members who signed up before its moment (late sign-ups skip it).
 * - The 24-hour reminder is due until the 2-hour moment, the 2-hour one until the start, so a late run
 *   never sends both at once.
 * - Each reminder is handled once per member and meeting (reminded_*_at), also across overlapping runs.
 * - A reminder whose delivery after the night delay would be at or after the start is skipped (FR-012).
 */
class RemindEventAttendees extends Command
{
    protected $signature = 'events:remind-attendees';

    protected $description = 'Send the 24-hour and 2-hour reminders to members going to TT Club meetings';

    /** kind => [hours before the start, flag column, start of the window in hours before the start] */
    private const KINDS = [
        'reminder_day' => ['hours' => 24, 'column' => 'reminded_day_at', 'until' => 2],
        'reminder_hour' => ['hours' => 2, 'column' => 'reminded_hour_at', 'until' => 0],
    ];

    public function handle(): int
    {
        if (! config('events.reminders_enabled')) {
            $this->info('Event reminders are switched off (EVENT_PUSH_REMINDERS_ENABLED).');

            return self::SUCCESS;
        }

        foreach (self::KINDS as $kind => $rule) {
            [$sent, $skipped] = $this->remind($kind, $rule['hours'], $rule['column'], $rule['until']);
            $this->info("{$kind}: sent {$sent}, skipped {$skipped}.");
        }

        return self::SUCCESS;
    }

    /** @return array{int, int} sent and skipped counts */
    private function remind(string $kind, int $hours, string $column, int $until): array
    {
        $now = now();
        $sent = 0;
        $skipped = 0;

        $attendees = EventAttendee::query()
            ->select('event_attendees.*')
            ->join('events', 'events.id', '=', 'event_attendees.event_id')
            ->join('event_types', 'event_types.id', '=', 'events.event_type_id')
            ->join('users', 'users.id', '=', 'event_attendees.user_id')
            ->where('event_types.alias', EventType::CLUB_ALIAS)
            // Deactivated members keep their mark in the history but get no reminders.
            ->where('users.active', true)
            ->where('events.active', true)
            ->where('events.event_date', '>', $now->copy()->addHours($until))
            ->where('events.event_date', '<=', $now->copy()->addHours($hours))
            ->whereNull("event_attendees.{$column}")
            // Signed up before this reminder's moment (user decision, spec Clarifications).
            ->whereRaw('event_attendees.created_at <= DATE_SUB(events.event_date, INTERVAL ? HOUR)', [$hours])
            ->with('event.eventType')
            ->get();

        foreach ($attendees as $attendee) {
            $event = $attendee->event;
            $deliverAt = EventPushWindow::deliveryTime($now);

            if ($deliverAt->gte($event->event_date)) {
                EventAttendee::query()->whereKey($attendee->id)->whereNull($column)->update([$column => $now]);
                $skipped++;

                continue;
            }

            // Claim and create together: a failure rolls back both, and the push jobs (database queue)
            // dispatched by Notification::created are inserted in the same transaction.
            $created = DB::transaction(function () use ($attendee, $column, $now, $event, $kind, $deliverAt) {
                $claimed = EventAttendee::query()->whereKey($attendee->id)->whereNull($column)->update([$column => $now]);

                if ($claimed !== 1) {
                    return false;
                }

                Notification::query()->create(NotificationFactory::eventReminder($event, $attendee->user_id, $kind, $deliverAt));

                return true;
            });

            $created ? $sent++ : $skipped++;
        }

        return [$sent, $skipped];
    }
}
