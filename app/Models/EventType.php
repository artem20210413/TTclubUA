<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laravel\Jetstream\HasProfilePhoto;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Class Publication
 *
 * @property int id
 * @property string name
 * @property string alias
 * @property int sort
 */
class EventType extends Model implements HasMedia
{
    use HasProfilePhoto;
    use InteractsWithMedia;

    /** Alias of TT Club meetings: only these have «Я буду», reminders and announcements. */
    public const CLUB_ALIAS = 'event_ttclubua';

    public $timestamps = false;
}
