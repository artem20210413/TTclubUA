<?php

namespace App\Http\Resources\User;

use App\Enum\EnumTypeMedia;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member shown by name and avatar only, e.g. in the list of who is going to a meeting.
 *
 * @mixin User
 */
class UserAvatarResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'profile_image' => $this->getFirstMediaUrl(EnumTypeMedia::PROFILE_PICTURE->value)
                ?: asset('storage/default/'.EnumTypeMedia::PROFILE_PICTURE->value.'.webp'),
        ];
    }
}
