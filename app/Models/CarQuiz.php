<?php

namespace App\Models;

use App\Services\Quiz\CarQuizService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Class CarQuiz
 *
 * @property int $id
 * @property \Illuminate\Support\Carbon $quiz_date День загадки (починається о config('quiz.day_starts_at') за Києвом)
 * @property int|null $car_id Загадане авто
 * @property int|null $owner_id Правильна відповідь: власник авто на момент створення загадки
 * @property array<int, int> $option_user_ids Три варіанти в порядку показу
 * @property int|null $first_user_id Хто першим відповів правильно
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read Car|null $car
 * @property-read User|null $owner
 * @property-read User|null $firstUser
 * @property-read \Illuminate\Database\Eloquent\Collection|CarQuizAnswer[] $answers
 */
class CarQuiz extends Model implements HasMedia
{
    use InteractsWithMedia;

    protected $fillable = [
        'quiz_date',
        'car_id',
        'owner_id',
        'option_user_ids',
        'first_user_id',
    ];

    protected $casts = [
        'quiz_date' => 'date:Y-m-d',
        'option_user_ids' => 'array',
    ];

    public function car(): BelongsTo
    {
        return $this->belongsTo(Car::class, 'car_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function firstUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'first_user_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(CarQuizAnswer::class, 'car_quiz_id');
    }

    public function answerOf(User $user): ?CarQuizAnswer
    {
        return $this->answers()->where('user_id', $user->id)->first();
    }

    /** Коли цю загадку змінить наступна. */
    public function closesAt(): Carbon
    {
        return Carbon::parse($this->quiz_date->toDateString().' '.config('quiz.day_starts_at'), CarQuizService::TIMEZONE)
            ->addDay();
    }
}
