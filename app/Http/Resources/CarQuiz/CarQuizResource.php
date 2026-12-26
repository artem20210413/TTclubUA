<?php

namespace App\Http\Resources\CarQuiz;

use App\Enum\EnumTypeMedia;
use App\Models\CarQuiz;
use App\Models\CarQuizAnswer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The quiz as the current member may see it: the owner and the car appear only after their answer.
 *
 * @mixin CarQuiz
 */
class CarQuizResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $answer = $this->answerOf($request->user());

        return [
            'id' => $this->id,
            'date' => $this->quiz_date->toDateString(),
            'closes_at' => $this->closesAt()->toIso8601String(),
            'state' => $answer ? 'answered' : 'new',
            'image_url' => $this->getFirstMediaUrl(EnumTypeMedia::PHOTO_QUIZ->value),
            'points_first' => config('quiz.points_first'),
            'points_correct' => config('quiz.points_correct'),
            'options' => $this->options(),
            'result' => $answer ? $this->result($answer) : null,
        ];
    }

    /**
     * All options have the same fields, so nothing points to the owner before the answer.
     *
     * @return array<int, CarQuizUserResource>
     */
    private function options(): array
    {
        $users = User::query()->with('media')->findMany($this->option_user_ids)->keyBy('id');

        return collect($this->option_user_ids)
            ->filter(fn (int $id) => $users->has($id))
            ->map(fn (int $id) => new CarQuizUserResource($users[$id]))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function result(CarQuizAnswer $answer): array
    {
        return [
            'is_correct' => $answer->is_correct,
            'points' => $answer->points,
            'is_first' => $this->first_user_id === $answer->user_id,
            'selected_user_id' => $answer->selected_user_id,
            'owner' => $this->owner ? new CarQuizUserResource($this->owner) : null,
            'car' => $this->car ? [
                'id' => $this->car->id,
                'title' => trim($this->car->model?->name.' '.$this->car->gene?->name),
                'license_plate' => $this->car->getGeneralLicensePlate(),
            ] : null,
            'answered_count' => $this->answers()->count(),
            'correct_count' => $this->answers()->where('is_correct', true)->count(),
        ];
    }
}
