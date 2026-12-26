<?php

namespace App\Http\Resources\CarQuiz;

use App\Enum\EnumTypeMedia;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member in the quiz result and tables: no personal data beyond the name and avatar.
 *
 * @mixin User
 */
class CarQuizUserResource extends JsonResource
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
