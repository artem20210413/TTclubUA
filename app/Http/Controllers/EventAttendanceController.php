<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ApiException;
use App\Http\Resources\User\UserAvatarResource;
use App\Models\Event;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * «Я буду» under a club meeting: sign up, leave, see who is going (specs/015-event-attend).
 */
class EventAttendanceController extends Controller
{
    public function attend(Request $request, Event $event)
    {
        try {
            if (! $event->isOpenForAttendance()) {
                throw new ApiException('Реєстрацію на цю подію закрито', 0, 409);
            }

            // createOrFirst: two taps at once end with one row instead of a unique-key error (FR-002).
            $event->attendees()->createOrFirst(['user_id' => $request->user()->id]);

            return success(data: $this->state($event, $request->user()->id));
        } catch (ApiException $e) {
            return error($e);
        }
    }

    public function unattend(Request $request, Event $event)
    {
        try {
            // After the start the list stays a record of who came (FR-003).
            if ($event->event_date === null || ! $event->event_date->isFuture()) {
                throw new ApiException('Подія вже почалася — відмітку не можна зняти.', 0, 409);
            }

            $event->attendees()->where('user_id', $request->user()->id)->delete();

            return success(data: $this->state($event, $request->user()->id));
        } catch (ApiException $e) {
            return error($e);
        }
    }

    /** Who is going: name and avatar only, earliest sign-up first, pages of at most 50 (FR-006). */
    public function attendees(Request $request, Event $event)
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 50);

        $users = User::query()
            ->join('event_attendees', 'event_attendees.user_id', '=', 'users.id')
            ->where('event_attendees.event_id', $event->id)
            ->orderBy('event_attendees.created_at')
            ->orderBy('event_attendees.id')
            ->select('users.*')
            ->with('media')
            ->paginate($perPage);

        return success(data: UserAvatarResource::collection($users));
    }

    /** @return array{attendees_count: int, is_attending: bool} */
    private function state(Event $event, int $userId): array
    {
        return [
            'attendees_count' => $event->attendees()->count(),
            'is_attending' => $event->attendees()->where('user_id', $userId)->exists(),
        ];
    }
}
