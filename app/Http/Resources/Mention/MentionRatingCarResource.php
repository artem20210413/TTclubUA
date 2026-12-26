<?php

namespace App\Http\Resources\Mention;

use App\Enum\EnumTypeMedia;
use App\Models\Car;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Авто в рейтингу фа-фа: без VIN і контактів власника.
 *
 * @mixin Car
 */
class MentionRatingCarResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => trim($this->model?->name.' '.$this->gene?->name),
            'license_plate' => $this->getGeneralLicensePlate(),
            'image' => $this->getFirstMediaUrl(EnumTypeMedia::PHOTO_COLLECTION->value)
                ?: asset('storage/default/car.webp'),
        ];
    }
}
