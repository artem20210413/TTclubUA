<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Jetstream\HasProfilePhoto;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Class Publication
 *
 * @property int id
 * @property int $user_id
 * @property int event_type_id
 * @property string title
 * @property string description
 * @property string place
 * @property \Carbon\Carbon|null event_date
 * @property string google_maps_url
 * @property bool $active
 * @property \Carbon\Carbon|null created_at
 * @property \Carbon\Carbon|null updated_at
 * @property int|null $attendees_count Скільки учасників іде (з withAttendance)
 * @property bool|null $is_attending Чи йде учасник, що запитує (з withAttendance)
 * @property-read EventType|null $eventType
 * @property-read \Illuminate\Database\Eloquent\Collection|EventAttendee[] $attendees
 */
class Event extends Model implements AuditableContract, HasMedia
{
    use HasProfilePhoto;
    use InteractsWithMedia;
    use \OwenIt\Auditing\Auditable;

    protected $fillable = [
        'user_id',
        'event_type_id',
        'title',
        'description',
        'place',
        'event_date',
        'google_maps_url',
        'active',
    ];

    protected $casts = [
        'event_date' => 'datetime',
        'active' => 'boolean',
    ];

    protected static function booted()
    {
        static::creating(function ($event) {
            /** @var Event $event */
            if (auth()->check() && empty($event->user_id)) {
                $event->user_id = auth()->id();
            }
        });

        // A moved meeting gets its reminders again, counted from the new date, but only those whose moment
        // for the new date is still ahead, so a small shift never repeats a reminder (specs/015-event-attend).
        static::updated(function (Event $event) {
            if (! $event->wasChanged('event_date') || $event->event_date === null) {
                return;
            }

            $reset = array_filter([
                'reminded_day_at' => $event->event_date->copy()->subHours(24)->isFuture(),
                'reminded_hour_at' => $event->event_date->copy()->subHours(2)->isFuture(),
            ]);

            if ($reset !== []) {
                $event->attendees()->update(array_fill_keys(array_keys($reset), null));
            }
        });
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function eventType(): BelongsTo
    {
        return $this->belongsTo(EventType::class);
    }

    public function attendees(): HasMany
    {
        return $this->hasMany(EventAttendee::class);
    }

    public function isClubMeeting(): bool
    {
        return $this->eventType?->alias === EventType::CLUB_ALIAS;
    }

    /** Members can sign up only for an active TT Club meeting that has not started (FR-001). */
    public function isOpenForAttendance(): bool
    {
        return $this->isClubMeeting()
            && $this->active
            && $this->event_date !== null
            && $this->event_date->isFuture();
    }

    public function scopeClubMeetings(Builder $query): Builder
    {
        return $query->whereHas('eventType', fn (Builder $q) => $q->where('alias', EventType::CLUB_ALIAS));
    }

    /** Adds attendees_count and is_attending (for $userId) in the same query (FR-005, FR-017). */
    public function scopeWithAttendance(Builder $query, ?int $userId): Builder
    {
        return $query
            ->withCount('attendees')
            ->withExists(['attendees as is_attending' => fn (Builder $q) => $q->where('user_id', $userId)]);
    }
}
