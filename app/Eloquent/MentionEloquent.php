<?php

namespace App\Eloquent;

use App\Enum\EnumImageQuality;
use App\Enum\EnumTypeMedia;
use App\Http\Requests\MentionRequest;
use App\Models\Car;
use App\Models\Color;
use App\Models\Mention;
use App\Models\User;
use App\Services\Image\ImageWebpService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Intervention\Image\Image;

class MentionEloquent
{
    /**
     * Різні авто для топу мисливців: id авто + власник на момент фа-фа (те саме авто з новим власником — інше авто).
     * У видаленого авто car_id = null, тому його id беремо зі знімка.
     */
    private const UNIQUE_CARS_SQL = "COUNT(DISTINCT CONCAT(COALESCE(car_id, JSON_UNQUOTE(JSON_EXTRACT(car_snapshot, '$.id'))), '-', COALESCE(caught_user_id, 0)))";

    public static function create(Car $car, User $owner, ?string $description, ?UploadedFile $file): Mention
    {

        $mention = new Mention();
        $mention->owner_id = $owner->id;
        $mention->car_id = $car->id;
        $mention->caught_user_id = $car->user_id;
        $mention->description = $description;
        $mention->car_snapshot = $car->toArray();

        $imageWebp = $file ? new ImageWebpService($file) : null;

//        if ($imageWebp) {
//            $gps = $imageWebp->getGps();
//            $mention->latitude = $gps['latitude'] ?? null;
//            $mention->longitude = $gps['longitude'] ?? null;
//        }

        $mention->save();

        if ($imageWebp) {
            $imageWebp->convert(EnumImageQuality::HD);
            $imageWebp->save($mention, EnumTypeMedia::PHOTO_MENTION);
        }

        return $mention;
    }

//    public static function create(Car $car, MentionRequest $request): Mention
//    {
//
//        $owner = auth()->user();
//
//        $description = $request->description;
//
//
//        $mention = new Mention();
//        $mention->owner_id = $owner->id;
//        $mention->car_id = $car->id;
//        $mention->description = $description;
//        $mention->save();
//
//        if ($file = $request->file('file')) {
//            $imageWebp = new ImageWebpService($file);
//            $imageWebp->convert(EnumImageQuality::HD);
//            $imageWebp->save($mention, EnumTypeMedia::PHOTO_MENTION);
//        }
//
//        return $mention;
//}

    public static function delete(Mention $mention): ?bool
    {
        self::fileDelete($mention);

        return $mention->delete();
    }

    public static function fileDelete(Mention $mention): void
    {
        if ($mention->hasMedia(EnumTypeMedia::PROFILE_PICTURE->value)) {
            $mention->getMedia(EnumTypeMedia::PROFILE_PICTURE->value)->each->delete();
        }
    }


    /** statistic */
    /**
     * @param $startOfMonth
     * @return string
     * Найактивніший день тижня
     */
    public static function getMostActiveDayWeek($startOfMonth)
    {
        $result = Mention::where('created_at', '>=', $startOfMonth)
            ->select(\DB::raw('DAYNAME(created_at) as day'), \DB::raw('count(*) as count'))
            ->groupBy('day')
            ->orderByDesc('count')
            ->first();

        if (!$result) {
            return '—';
        }
        return \Carbon\Carbon::parse($result->date)->locale('uk')->dayName;
    }

    /**
     * Найактивніша конкретна дата за період
     * @param $startOfMonth
     * @return string
     */
    public static function getMostActiveDay(Carbon $periodStart, Carbon $periodEnd): string
    {
        // Шукаємо дату, в яку було зроблено найбільше записів
        $result = Mention::where('created_at', '>=', $periodStart)
            ->where('created_at', '<=', $periodEnd)
            ->select(\DB::raw('DATE(created_at) as date'), \DB::raw('count(*) as count'))
            ->groupBy('date')
            ->orderByDesc('count')
            ->first();

        if (!$result) {
            return '—';
        }

        return \Carbon\Carbon::parse($result->date)
            ->locale('uk')
            ->isoFormat('D MMMM');
    }

    /**
     * @param $startOfMonth
     * @return mixed
     * Найпопулярніший колір
     */
    public static function getMostSpottedColor(Carbon $periodStart, Carbon $periodEnd): ?Color
    {
        // Отримуємо статистику по ID кольору
        $stat = Mention::join('cars', 'mentions.car_id', '=', 'cars.id')
            ->where('mentions.created_at', '>=', $periodStart)
            ->where('mentions.created_at', '<=', $periodEnd)
            ->select('cars.color_id', \DB::raw('count(*) as count'))
            ->groupBy('cars.color_id')
            ->orderByDesc('count')
            ->first();

        if (!$stat || !$stat->color_id) return null;

        // Знаходимо модель кольору
        $color = \App\Models\Color::find($stat->color_id);

        if ($color) {
            // Додаємо кількість згадок в об'єкт моделі
            $color->mentions_count = $stat->count;
        }

        return $color;
    }

    /**
     * Фа-фа, які враховуються в топах: усі, крім надісланих власному авто.
     */
    private static function ratedMentions(Carbon $periodStart, Carbon $periodEnd): Builder
    {
        return Mention::query()
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->where(fn (Builder $query) => $query
                ->whereNull('caught_user_id')
                ->orWhereColumn('caught_user_id', '!=', 'owner_id'));
    }

    /**
     * Фа-фа для топу авто: авто не видалене, і фа-фа отримане за його нинішнього власника.
     */
    private static function ratedCarMentions(Carbon $periodStart, Carbon $periodEnd): Builder
    {
        return self::ratedMentions($periodStart, $periodEnd)
            ->whereHas('car', fn (Builder $query) => $query
                ->whereNull('mentions.caught_user_id')
                ->orWhereColumn('mentions.caught_user_id', 'cars.user_id'));
    }

    public static function getTopHunters(Carbon $startOfMonth, Carbon $periodEnd, int $limit = 3): Collection
    {
        // 1. Отримуємо унікальні значення кількості УНІКАЛЬНИХ авто для ТОП-3 місць
        $topCounts = self::ratedMentions($startOfMonth, $periodEnd)
            ->select(DB::raw(self::UNIQUE_CARS_SQL.' as unique_cars_count'))
            ->groupBy('owner_id')
            ->orderByDesc('unique_cars_count')
            ->distinct()
            ->limit($limit)
            ->pluck('unique_cars_count');

        if ($topCounts->isEmpty()) {
            return new Collection();
        }


        $placeholders = implode(',', array_fill(0, count($topCounts), '?'));

        // 2. Витягуємо мисливців, рахуючи ОБИДВА показника
        return self::ratedMentions($startOfMonth, $periodEnd)
            ->select(
                'owner_id',
                DB::raw(self::UNIQUE_CARS_SQL.' as unique_cars_count'), // Унікальні
                DB::raw('COUNT(*) as total_mentions_count')             // Усі підряд
            )
            ->groupBy('owner_id')
            ->havingRaw(self::UNIQUE_CARS_SQL." IN ($placeholders)", $topCounts->toArray())
            ->orderByDesc('unique_cars_count')
            ->with('owner')
            ->get()
            ->map(function ($stat) {
                $user = $stat->owner;
                if ($user) {
                    // Додаємо обидва показника в об'єкт юзера
                    $user->unique_cars_count = (int)$stat->unique_cars_count;
                    $user->total_mentions_count = (int)$stat->total_mentions_count;
                }
                return $user;
            })
            ->filter();
    }
//    /**
//     * @param $startOfMonth
//     * @return mixed
//     * ТОП «Мисливець» (найактивніший споттер)
//     */
//    public static function getTopHunter($startOfMonth): ?User
//    {
//        // Отримуємо статистику
//        $stat = Mention::where('created_at', '>=', $startOfMonth)
//            ->select('owner_id', \DB::raw('count(*) as count'))
//            ->groupBy('owner_id')
//            ->orderByDesc('count')
//            ->first();
//
//        if (!$stat) return null;
//
//        // Отримуємо модель користувача
//        $user = $stat->owner;
//
//        if ($user) {
//            // Записуємо кількість прямо в об'єкт
//            $user->mentions_count = $stat->count;
//        }
//
//        return $user;
//    }

    public static function getTopCars(Carbon $startOfMonth, Carbon $periodEnd, int $limit = 3): Collection
    {
        // 1. Отримуємо унікальні значення кількості згадок для ТОП-3 балів
        $topCounts = self::ratedCarMentions($startOfMonth, $periodEnd)
            ->select(DB::raw('count(*) as mentions_count'))
            ->groupBy('car_id')
            ->orderByDesc('mentions_count')
            ->distinct()
            ->limit($limit)
            ->pluck('mentions_count');

        if ($topCounts->isEmpty()) {
            return new Collection();
        }

        // 2. Витягуємо всі машини, які набрали таку кількість балів
        // Оскільки ми використовуємо агрегатор count(*), нам потрібно
        // порівняти результат через havingRaw
        $placeholders = implode(',', array_fill(0, count($topCounts), '?'));

        return self::ratedCarMentions($startOfMonth, $periodEnd)
            ->select('car_id', DB::raw('count(*) as mentions_count'))
            ->groupBy('car_id')
            ->havingRaw("count(*) IN ($placeholders)", $topCounts->toArray())
            ->orderByDesc('mentions_count')
            ->with(['car.user'])
            ->get()
            ->map(function ($stat) {
                $car = $stat->car;
                if ($car) {
                    // Додаємо кількість згадок як динамічну властивість моделі Car
                    $car->mentions_count = $stat->mentions_count;
                }
                return $car;
            })
            ->filter();
    }
//    /**
//     * ТОП-3 найпомітніших автомобілів за період
//     * @param $startOfMonth
//     * @return \Illuminate\Database\Eloquent\Collection
//     */
//    public static function getTopCars($startOfMonth, int $count = 3): Collection
//    {
//        // Отримуємо статистику для топ-3
//        $stats = Mention::where('created_at', '>=', $startOfMonth)
//            ->select('car_id', \DB::raw('count(*) as mentions_count'))
//            ->groupBy('car_id')
//            ->orderByDesc('mentions_count')
//            ->limit($count)
//            ->get();
//
//        // Перетворюємо статистику в колекцію моделей Car з доданим показником count
//        return $stats->map(function ($stat) {
//            $car = $stat->car;
//            if ($car) {
//                $car->mentions_count = $stat->mentions_count;
//            }
//            return $car;
//        })->filter(); // filter прибере null, якщо раптом машина була видалена з бази
//    }

    /**
     * @param $startOfMonth
     * @return mixed
     * Підрахунок загальної кількості згадок за місяць
     */
    public static function getTotalMentions(Carbon $periodStart, Carbon $periodEnd)
    {
        return Mention::where('created_at', '>=', $periodStart)->where('created_at', '<=', $periodEnd)->count();
    }

    public static function getTotalAllMentions()
    {
        return Mention::all()->count();
    }
}
