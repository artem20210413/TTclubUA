<?php

namespace App\Http\Resources\User;

use App\Enum\EnumTypeMedia;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An upcoming birthday for the app's home screen: no personal data beyond name, avatar and the has_app_login flag.
 *
 * @mixin User
 */
class UserBirthdayResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $today = Carbon::today();
        $daysUntil = $this->daysUntilBirthday($today);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'profile_image' => $this->getFirstMediaUrl(EnumTypeMedia::PROFILE_PICTURE->value)
                ?: asset('storage/default/'.EnumTypeMedia::PROFILE_PICTURE->value.'.webp'),
            'birthday' => $this->nextBirthday($today)?->format('d.m'),
            'days_until' => $daysUntil,
            'is_today' => $daysUntil === 0,
            'has_app_login' => $this->hasAppLogin(),
        ];
    }
}
