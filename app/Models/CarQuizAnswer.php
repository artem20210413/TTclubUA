<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Class CarQuizAnswer
 *
 * @property int $id
 * @property int $car_quiz_id
 * @property int $user_id Хто відповів
 * @property int $selected_user_id Кого обрав власником
 * @property bool $is_correct
 * @property int $points
 * @property \Illuminate\Support\Carbon $answered_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property \Illuminate\Support\Carbon $updated_at
 * @property-read CarQuiz $quiz
 * @property-read User $user
 */
class CarQuizAnswer extends Model
{
    protected $fillable = [
        'car_quiz_id',
        'user_id',
        'selected_user_id',
        'is_correct',
        'points',
        'answered_at',
    ];

    protected $casts = [
        'is_correct' => 'boolean',
        'answered_at' => 'datetime',
    ];

    public function quiz(): BelongsTo
    {
        return $this->belongsTo(CarQuiz::class, 'car_quiz_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
