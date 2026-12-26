<?php

namespace App\Models;

use App\Enum\EnumHomeBannerStatus;
use Illuminate\Database\Eloquent\Model;

/**
 * Class HomeBanner
 *
 * @property int $id
 * @property string $key Ключ банера головного екрана (merch, partners, costs, world_map, draws, bazaar, birthdays, quiz)
 * @property EnumHomeBannerStatus $status Статус: active, inactive, hidden, admin_only
 * @property int $position Місце блоку на головному екрані: менше число — вище
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class HomeBanner extends Model
{
    protected $fillable = [
        'key',
        'status',
        'position',
    ];

    protected $casts = [
        'status' => EnumHomeBannerStatus::class,
        'position' => 'integer',
    ];
}
