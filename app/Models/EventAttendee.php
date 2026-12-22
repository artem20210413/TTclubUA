<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Class EventAttendee
 *
 * @property int $id
 * @property int $event_id Зустріч
 * @property int $user_id Учасник, який іде
 * @property \Carbon\Carbon|null $reminded_day_at Коли оброблено нагадування за 24 години
 * @property \Carbon\Carbon|null $reminded_hour_at Коли оброблено нагадування за 2 години
 * @property \Carbon\Carbon $created_at Коли учасник відмітився
 * @property \Carbon\Carbon $updated_at
 * @property-read Event $event
 * @property-read User $user
 */
class EventAttendee extends Model
{
    protected $fillable = [
        'event_id',
        'user_id',
    ];

    protected $casts = [
        'reminded_day_at' => 'datetime',
        'reminded_hour_at' => 'datetime',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
