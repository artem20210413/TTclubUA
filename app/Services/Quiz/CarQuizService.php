<?php

namespace App\Services\Quiz;

use App\Enum\EnumTypeMedia;
use App\Http\Controllers\Api\ApiException;
use App\Models\Car;
use App\Models\CarQuiz;
use App\Models\CarQuizAnswer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * The "Чия це TT?" game: today's quiz and answers to it. Scores and tables are in CarQuizStatsService.
 */
class CarQuizService
{
    /** The quiz changes by Kyiv time whatever APP_TIMEZONE is. */
    public const TIMEZONE = 'Europe/Kyiv';

    /** The date of the quiz day going on now: before day_starts_at it is still yesterday. */
    public function today(): Carbon
    {
        $now = Carbon::now(self::TIMEZONE);

        return $now->format('H:i') < config('quiz.day_starts_at')
            ? $now->subDay()->startOfDay()
            : $now->startOfDay();
    }

    public function find(Carbon $date): ?CarQuiz
    {
        return CarQuiz::query()->where('quiz_date', $date->toDateString())->first();
    }

    /**
     * Today's quiz, created if missing: normally by quiz:create at day_starts_at, else by the first request.
     * Null when there are not enough cars or owners.
     */
    public function current(): ?CarQuiz
    {
        $date = $this->today();

        return $this->find($date) ?? $this->create($date);
    }

    /**
     * A repeated answer returns the saved one, so the app can safely retry after a lost connection.
     *
     * @throws ApiException
     */
    public function answer(CarQuiz $quiz, User $user, int $selectedUserId): CarQuizAnswer
    {
        return DB::transaction(function () use ($quiz, $user, $selectedUserId) {
            // Answers to one quiz go one by one: one answer per member and only one first.
            $quiz = CarQuiz::query()->lockForUpdate()->findOrFail($quiz->id);

            if ($saved = $quiz->answerOf($user)) {
                return $saved;
            }

            if ($quiz->quiz_date->toDateString() !== $this->today()->toDateString()) {
                throw new ApiException('Ця загадка вже закрита', 0, 409);
            }

            if (! in_array($selectedUserId, $quiz->option_user_ids, true)) {
                throw new ApiException('Такого варіанта немає', 0, 422);
            }

            $isCorrect = $selectedUserId === $quiz->owner_id;
            $isFirst = $isCorrect && $quiz->first_user_id === null;

            if ($isFirst) {
                $quiz->update(['first_user_id' => $user->id]);
            }

            return $quiz->answers()->create([
                'user_id' => $user->id,
                'selected_user_id' => $selectedUserId,
                'is_correct' => $isCorrect,
                'points' => match (true) {
                    $isFirst => config('quiz.points_first'),
                    $isCorrect => config('quiz.points_correct'),
                    default => 0,
                },
                'answered_at' => now(),
            ]);
        });
    }

    private function create(Carbon $date): ?CarQuiz
    {
        $choice = $this->choose($date);

        if ($choice === null) {
            return null;
        }

        [$car, $photo, $optionIds] = $choice;

        try {
            $quiz = DB::transaction(function () use ($date, $car, $photo, $optionIds) {
                $quiz = CarQuiz::create([
                    'quiz_date' => $date->toDateString(),
                    'car_id' => $car->id,
                    'owner_id' => $car->user_id,
                    'option_user_ids' => $optionIds,
                ]);

                // A copy under a random name: /api/car/search returns the original URL together with the owner.
                $quiz->addMedia($photo->getPath())
                    ->preservingOriginal()
                    ->usingFileName(Str::uuid().'.webp')
                    ->toMediaCollection(EnumTypeMedia::PHOTO_QUIZ->value);

                return $quiz;
            });
        } catch (UniqueConstraintViolationException) {
            // A parallel request has just created today's quiz.
            return $this->find($date);
        }

        $this->deleteOldPhotos($date);

        return $quiz;
    }

    /**
     * @return array{Car, Media, array<int, int>}|null the car, its photo and three shuffled option ids
     */
    private function choose(Carbon $date): ?array
    {
        $cars = Car::query()
            ->where('active', 1)
            ->whereHas('user', fn ($query) => $query->where('active', 1))
            ->with(['user', 'media'])
            ->get()
            ->shuffle();

        $recentCarIds = CarQuiz::query()
            ->where('quiz_date', '>=', $date->copy()->subDays(config('quiz.repeat_days'))->toDateString())
            ->pluck('car_id');

        // Recently used cars go last: they are taken only when no other car fits.
        [$recent, $fresh] = $cars->partition(fn (Car $car) => $recentCarIds->contains($car->id));

        foreach ($fresh->concat($recent) as $car) {
            $photo = $car->getFirstMedia(EnumTypeMedia::PHOTO_COLLECTION->value);

            if (! $photo || ! is_file($photo->getPath())) {
                continue;
            }

            $others = $this->otherOwners($car, $cars);

            if ($others->count() === 2) {
                return [$car, $photo, $others->pluck('id')->push($car->user_id)->shuffle()->all()];
            }
        }

        return null;
    }

    /**
     * Two owners with names different from the right one and from each other, of the same car generation if possible.
     *
     * @param  Collection<int, Car>  $cars  shuffled
     * @return Collection<int, User>
     */
    private function otherOwners(Car $car, Collection $cars): Collection
    {
        $nameKey = fn (User $user) => mb_strtolower(trim($user->name));

        return $cars
            ->sortBy(fn (Car $other) => $other->gene_id === $car->gene_id ? 0 : 1)
            ->map(fn (Car $other) => $other->user)
            ->reject(fn (User $user) => $user->id === $car->user_id || $nameKey($user) === $nameKey($car->user))
            ->unique($nameKey)
            ->take(2)
            ->values();
    }

    private function deleteOldPhotos(Carbon $date): void
    {
        CarQuiz::query()
            ->where('quiz_date', '<', $date->copy()->subDays(config('quiz.image_keep_days'))->toDateString())
            ->has('media')
            ->get()
            ->each(fn (CarQuiz $quiz) => $quiz->clearMediaCollection(EnumTypeMedia::PHOTO_QUIZ->value));
    }
}
