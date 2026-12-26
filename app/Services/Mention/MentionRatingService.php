<?php

namespace App\Services\Mention;

use App\Http\Resources\CarQuiz\CarQuizUserResource;
use App\Http\Resources\Mention\MentionRatingCarResource;
use App\Models\Car;
use App\Models\Mention;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Рейтинг фа-фа: одні правила для застосунку й щомісячного топу в Telegram.
 * Фа-фа власному авто не рахуються; хто вийшов із клубу, місць не займає; у рівних місце спільне: 1, 2, 2, 3.
 */
class MentionRatingService
{
    public const PERIOD_MONTH = 'month';

    public const PERIOD_ALL = 'all';

    /** Місяць у рейтингу календарний за Києвом, у якому б поясі застосунок не зберігав час. */
    private const TIMEZONE = 'Europe/Kyiv';

    private const SUMMARY_PLACES = 3;

    private const SUMMARY_PER_PLACE = 3;

    private const PER_PAGE = 20;

    /** У видаленого авто car_id = null, тому його id беремо зі знімка. */
    private const CAR_ID_SQL = "COALESCE(car_id, JSON_UNQUOTE(JSON_EXTRACT(car_snapshot, '$.id')))";

    /**
     * Цифри учасника й перші місця мисливців та авто.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user, string $period): array
    {
        $from = $this->periodStart($period);
        $hunters = $this->hunters($from);
        $mine = $hunters->firstWhere('user_id', $user->id);

        return [
            'period' => $period,
            'me' => [
                'sent' => $mine->total ?? 0,
                'unique_cars' => $mine->unique_cars ?? 0,
                'received' => $this->countedMentions($from)->where('caught_user_id', $user->id)->count(),
                'place' => $mine->place ?? null,
            ],
            'hunters' => $this->places($hunters, 'unique_cars', 'users', $user, $this->withUsers(...)),
            'cars' => $this->places($this->cars($from), 'count', 'cars', $user, fn (Collection $rows) => $this->withCars($rows)
                ->each(fn (object $row) => $row->item = $row->item->resolve() + ['user' => $row->owner])),
        ];
    }

    public function huntersPage(string $period): LengthAwarePaginator
    {
        return $this->page($this->hunters($this->periodStart($period)), fn (Collection $rows) => $this->withUsers($rows)
            ->map(fn (object $row) => [
                'place' => $row->place,
                'user' => $row->item,
                'unique_cars' => $row->unique_cars,
                'total' => $row->total,
            ]));
    }

    public function carsPage(string $period): LengthAwarePaginator
    {
        return $this->page($this->cars($this->periodStart($period)), fn (Collection $rows) => $this->withCars($rows)
            ->map(fn (object $row) => [
                'place' => $row->place,
                'car' => $row->item,
                'user' => $row->owner,
                'count' => $row->count,
            ]));
    }

    /**
     * Мисливці з місцями. Місце визначає кількість різних авто; авто з іншим власником — інше авто.
     *
     * @return Collection<int, object{place: int, user_id: int, unique_cars: int, total: int}>
     */
    public function hunters(?Carbon $from = null, ?Carbon $to = null): Collection
    {
        $caughtCars = $this->countedMentions($from, $to)
            ->selectRaw('owner_id, COUNT(*) as mentions_count, MIN(created_at) as first_at')
            ->groupBy('owner_id', DB::raw(self::CAR_ID_SQL), 'caught_user_id');

        $rows = DB::query()
            ->fromSub($caughtCars, 'caught_cars')
            ->join('users', 'users.id', '=', 'caught_cars.owner_id')
            ->where('users.active', 1)
            ->groupBy('users.id')
            ->selectRaw('users.id as user_id, COUNT(*) as unique_cars, SUM(mentions_count) as total')
            ->orderByDesc('unique_cars')
            ->orderByDesc('total')
            ->orderByRaw('MAX(first_at)')
            ->orderBy('users.id')
            ->get()
            ->each(fn (object $row) => $row->total = (int) $row->total);

        return $this->ranked($rows, 'unique_cars');
    }

    /**
     * Авто з місцями: лише не видалені й лише фа-фа, отримані за нинішнього власника.
     *
     * @return Collection<int, object{place: int, car_id: int, user_id: int, count: int}>
     */
    public function cars(?Carbon $from = null, ?Carbon $to = null): Collection
    {
        $rows = $this->countedMentions($from, $to)
            ->join('cars', 'cars.id', '=', 'mentions.car_id')
            ->join('users', 'users.id', '=', 'cars.user_id')
            ->where('users.active', 1)
            ->where(fn (Builder $query) => $query
                ->whereNull('mentions.caught_user_id')
                ->orWhereColumn('mentions.caught_user_id', 'cars.user_id'))
            ->groupBy('cars.id', 'cars.user_id')
            ->selectRaw('cars.id as car_id, cars.user_id, COUNT(*) as count')
            ->orderByDesc('count')
            ->orderByRaw('MAX(mentions.created_at)')
            ->orderBy('cars.id')
            ->toBase()
            ->get();

        return $this->ranked($rows, 'count');
    }

    /** Фа-фа, які враховуються в рейтингу: усі, крім надісланих власному авто. */
    private function countedMentions(?Carbon $from = null, ?Carbon $to = null): Builder
    {
        return Mention::query()
            ->when($from, fn (Builder $query) => $query->where('mentions.created_at', '>=', $from))
            ->when($to, fn (Builder $query) => $query->where('mentions.created_at', '<=', $to))
            ->where(fn (Builder $query) => $query
                ->whereNull('mentions.caught_user_id')
                ->orWhereColumn('mentions.caught_user_id', '!=', 'mentions.owner_id'));
    }

    private function periodStart(string $period): ?Carbon
    {
        return $period === self::PERIOD_ALL
            ? null
            : Carbon::now(self::TIMEZONE)->startOfMonth()->setTimezone(config('app.timezone'));
    }

    /** Додає місця рядкам, уже відсортованим за $key. */
    private function ranked(Collection $rows, string $key): Collection
    {
        $place = 0;
        $previous = null;

        return $rows->each(function (object $row) use ($key, &$place, &$previous) {
            if ($row->{$key} !== $previous) {
                $place++;
                $previous = $row->{$key};
            }

            $row->place = $place;
        });
    }

    /**
     * Перші місця, на кожному кілька перших рядків і загальна кількість.
     *
     * @return array<int, array<string, mixed>>
     */
    private function places(Collection $rows, string $valueKey, string $listKey, User $user, callable $withItems): array
    {
        $places = $rows->where('place', '<=', self::SUMMARY_PLACES)->groupBy('place');
        $shown = $withItems($places->flatMap(fn (Collection $group) => $group->take(self::SUMMARY_PER_PLACE)))
            ->groupBy('place');

        return $places
            ->map(fn (Collection $group, int $place) => [
                'place' => $place,
                $valueKey => $group->first()->{$valueKey},
                "{$listKey}_count" => $group->count(),
                'is_mine' => $group->contains('user_id', $user->id),
                $listKey => $shown->get($place, collect())->pluck('item')->all(),
            ])
            ->values()
            ->all();
    }

    private function page(Collection $rows, callable $present): LengthAwarePaginator
    {
        $page = Paginator::resolveCurrentPage();

        return (new LengthAwarePaginator(
            $present($rows->forPage($page, self::PER_PAGE))->values(),
            $rows->count(),
            self::PER_PAGE,
            $page,
            ['path' => Paginator::resolveCurrentPath()],
        ))->withQueryString();
    }

    private function withUsers(Collection $rows): Collection
    {
        $users = User::query()->with('media')->findMany($rows->pluck('user_id'))->keyBy('id');

        return $rows
            ->filter(fn (object $row) => $users->has($row->user_id))
            ->each(fn (object $row) => $row->item = new CarQuizUserResource($users[$row->user_id]));
    }

    private function withCars(Collection $rows): Collection
    {
        $cars = Car::query()->with(['media', 'model', 'gene', 'user'])->findMany($rows->pluck('car_id'))->keyBy('id');

        return $rows
            ->filter(fn (object $row) => $cars->has($row->car_id))
            ->each(function (object $row) use ($cars) {
                $car = $cars[$row->car_id];
                $row->item = new MentionRatingCarResource($car);
                $row->owner = ['id' => $car->user->id, 'name' => $car->user->name];
            });
    }
}
