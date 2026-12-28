<?php

namespace App\Services\Quiz;

use App\Http\Resources\CarQuiz\CarQuizUserResource;
use App\Models\CarQuiz;
use App\Models\CarQuizAnswer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Scores of the "Чия це TT?" game. Tables list everyone who played, with places.
 * Everything is counted from answers; the month is the month of the quiz day.
 */
class CarQuizStatsService
{
    private const RECORDS_CACHE_KEY = 'car_quiz:records';

    private const RECORDS_CACHE_SECONDS = 600;

    public function __construct(private readonly CarQuizService $quizzes) {}

    /**
     * @return array<string, int|null>
     */
    public function me(User $user): array
    {
        $scores = $this->monthScores($this->quizzes->today());
        $byPoints = $this->topPoints($scores)->firstWhere('user_id', $user->id);
        $byTries = $this->topTries($scores)->firstWhere('user_id', $user->id);

        return [
            'points' => $byPoints['points'] ?? 0,
            'place' => $byPoints['place'] ?? null,
            'tries' => $byTries['tries'] ?? 0,
            'tries_place' => $byTries['place'] ?? null,
            'streak' => $this->currentStreak($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(User $user): array
    {
        $today = $this->quizzes->today();
        $scores = $this->monthScores($today);
        $lastMonthScores = $this->monthScores($today->copy()->subMonthNoOverflow());
        $records = $this->records();

        return [
            'today' => $this->today($today),
            'month' => $today->format('Y-m'),
            'top_points' => $this->withUsers($this->topPoints($scores), ['points', 'tries']),
            'top_tries' => $this->withUsers($this->topTries($scores), ['points', 'tries']),
            'last_month' => $this->withUsers($this->topPoints($lastMonthScores), ['points', 'tries']),
            'best_streaks' => $this->withUsers($records['streaks'], ['streak']),
            'most_first' => $this->withUsers($records['first'], ['count']),
            'my' => $this->my($user, $scores),
        ];
    }

    /** Call after a new answer, so that the member sees themselves in the records at once. */
    public function forgetRecords(): void
    {
        Cache::forget(self::RECORDS_CACHE_KEY);
    }

    /**
     * @return array<string, mixed>
     */
    private function today(Carbon $date): array
    {
        $quiz = $this->quizzes->find($date);

        if (! $quiz) {
            return ['answered_count' => 0, 'correct_count' => 0, 'first' => null, 'correct' => []];
        }

        $correct = $quiz->answers()
            ->where('is_correct', true)
            ->whereHas('user', fn ($query) => $query->where('active', 1))
            ->with('user.media')
            ->orderBy('answered_at')
            ->orderBy('id')
            ->get();

        return [
            'answered_count' => $quiz->answers()->count(),
            'correct_count' => $quiz->answers()->where('is_correct', true)->count(),
            'first' => $quiz->firstUser?->active ? new CarQuizUserResource($quiz->firstUser) : null,
            'correct' => CarQuizUserResource::collection($correct->pluck('user')),
        ];
    }

    /**
     * Points and place of the month, the rest for all time.
     *
     * @return array<string, int|null>
     */
    private function my(User $user, Collection $monthScores): array
    {
        $month = $this->topPoints($monthScores)->firstWhere('user_id', $user->id);
        $answered = CarQuizAnswer::query()->where('user_id', $user->id)->count();
        $correct = CarQuizAnswer::query()->where('user_id', $user->id)->where('is_correct', true)->count();

        return [
            'points' => $month['points'] ?? 0,
            'place' => $month['place'] ?? null,
            'total_points' => (int) CarQuizAnswer::query()->where('user_id', $user->id)->sum('points'),
            'answered' => $answered,
            'correct' => $correct,
            'percent' => $answered ? (int) round($correct / $answered * 100) : 0,
            'streak' => $this->currentStreak($user),
            'best_streak' => $this->bestStreaks($user)[$user->id] ?? 0,
            'first_count' => CarQuiz::query()->where('first_user_id', $user->id)->count(),
        ];
    }

    /**
     * Month totals of active members, by name.
     *
     * @return Collection<int, array{user_id: int, points: int, tries: int, correct: int}>
     */
    private function monthScores(Carbon $month): Collection
    {
        return CarQuizAnswer::query()
            ->join('car_quizzes', 'car_quizzes.id', '=', 'car_quiz_answers.car_quiz_id')
            ->join('users', 'users.id', '=', 'car_quiz_answers.user_id')
            ->where('users.active', 1)
            ->whereBetween('car_quizzes.quiz_date', [
                $month->copy()->startOfMonth()->toDateString(),
                $month->copy()->endOfMonth()->toDateString(),
            ])
            ->groupBy('users.id', 'users.name')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->selectRaw('users.id as user_id, SUM(points) as points, COUNT(*) as tries, SUM(is_correct) as correct')
            ->toBase()
            ->get()
            ->map(fn (object $row) => array_map('intval', (array) $row));
    }

    private function topPoints(Collection $scores): Collection
    {
        return $this->ranked($scores, 'points', 'correct');
    }

    private function topTries(Collection $scores): Collection
    {
        return $this->ranked($scores, 'tries', 'points');
    }

    /**
     * Sorts rows by $key, then by $tieBreaker (the sort is stable, so then by name) and adds places.
     * Rows with equal $key share a place, and no place is skipped: 1, 2, 2, 3.
     */
    private function ranked(Collection $rows, string $key, ?string $tieBreaker = null): Collection
    {
        $place = 0;
        $previous = null;

        return $rows
            ->sort(fn (array $a, array $b) => [$b[$key], $b[$tieBreaker] ?? 0] <=> [$a[$key], $a[$tieBreaker] ?? 0])
            ->values()
            ->map(function (array $row) use ($key, &$place, &$previous) {
                if ($row[$key] !== $previous) {
                    $place++;
                    $previous = $row[$key];
                }

                return ['place' => $place] + $row;
            });
    }

    /**
     * @param  Collection<int, array<string, int>>  $rows
     * @param  array<int, string>  $fields
     * @return array<int, array<string, mixed>>
     */
    private function withUsers(Collection $rows, array $fields): array
    {
        $users = User::query()->with('media')->findMany($rows->pluck('user_id'))->keyBy('id');

        return $rows
            ->filter(fn (array $row) => $users->has($row['user_id']))
            ->map(fn (array $row) => [
                'place' => $row['place'],
                'user' => new CarQuizUserResource($users[$row['user_id']]),
                ...array_intersect_key($row, array_flip($fields)),
            ])
            ->values()
            ->all();
    }

    /** Quizzes answered in a row up to now; today's quiz does not break the streak until it is over. */
    private function currentStreak(User $user): int
    {
        $today = $this->quizzes->today()->toDateString();
        $answered = CarQuizAnswer::query()->where('user_id', $user->id)->pluck('car_quiz_id')->flip();
        $quizDates = CarQuiz::query()
            ->where('quiz_date', '<=', $today)
            ->orderByDesc('quiz_date')
            ->toBase()
            ->pluck('quiz_date', 'id');
        $streak = 0;

        foreach ($quizDates as $id => $date) {
            if ($answered->has($id)) {
                $streak++;
            } elseif ($date !== $today) {
                break;
            }
        }

        return $streak;
    }

    /**
     * The longest streak of every member (or of one member).
     *
     * @return array<int, int> user id => quizzes in a row
     */
    private function bestStreaks(?User $user = null): array
    {
        $positions = CarQuiz::query()->orderBy('quiz_date')->pluck('id')->flip();
        $answers = CarQuizAnswer::query()
            ->join('car_quizzes', 'car_quizzes.id', '=', 'car_quiz_answers.car_quiz_id')
            ->when($user, fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('user_id')
            ->orderBy('quiz_date')
            ->toBase()
            ->select('user_id', 'car_quiz_id')
            ->cursor();

        $best = [];
        $streak = 0;
        $previousUserId = null;
        $previousPosition = null;

        foreach ($answers as $answer) {
            $position = $positions[$answer->car_quiz_id];
            $continues = $answer->user_id === $previousUserId && $position === $previousPosition + 1;
            $streak = $continues ? $streak + 1 : 1;
            $best[$answer->user_id] = max($best[$answer->user_id] ?? 0, $streak);
            $previousUserId = $answer->user_id;
            $previousPosition = $position;
        }

        return $best;
    }

    /**
     * All-time records of active members. Only raw numbers are cached: a member deactivated later
     * must not keep a place.
     *
     * @return array{streaks: Collection, first: Collection}
     */
    private function records(): array
    {
        $values = Cache::remember(self::RECORDS_CACHE_KEY, self::RECORDS_CACHE_SECONDS, fn () => [
            'streaks' => $this->bestStreaks(),
            'first' => CarQuiz::query()
                ->whereNotNull('first_user_id')
                ->groupBy('first_user_id')
                ->selectRaw('first_user_id, COUNT(*) as total')
                ->pluck('total', 'first_user_id')
                ->all(),
        ]);
        $activeIds = User::query()->where('active', 1)->orderBy('name')->orderBy('id')->pluck('id');

        $table = fn (array $values, string $field) => $this->ranked(
            $activeIds
                ->filter(fn (int $id) => isset($values[$id]))
                ->map(fn (int $id) => ['user_id' => $id, $field => (int) $values[$id]]),
            $field,
        );

        return [
            'streaks' => $table($values['streaks'], 'streak'),
            'first' => $table($values['first'], 'count'),
        ];
    }
}
