<?php

use App\Models\User;
use Carbon\Carbon;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-11-20 12:00:00', 'Europe/Kyiv'));
    $this->me = User::factory()->create();
});

/** @return array<string, mixed> */
function rating(User $user, string $path = '', string $query = ''): array
{
    return test()->actingAs($user, 'sanctum')->getJson("/api/mention/stats$path?$query")->assertOk()->json();
}

/** Every fa-fa is to another car. */
function catchNewCars(User $hunter, int $count, string $at = '2026-11-10 12:00:00'): void
{
    for ($i = 0; $i < $count; $i++) {
        faFa($hunter, topCar(), $at);
    }
}

it('returns zeros and empty tops without fa-fa', function () {
    expect(rating($this->me)['data'])->toBe([
        'period' => 'month',
        'me' => ['sent' => 0, 'unique_cars' => 0, 'received' => 0, 'place' => null],
        'hunters' => [],
        'cars' => [],
    ]);
});

it('returns the summary in the agreed format without private fields', function () {
    $owner = User::factory()->create();
    $car = topCar($owner);
    $car->update(['personalized_license_plate' => 'QUATTRO']);
    faFa($this->me, $car);
    faFa($this->me, $car);

    $data = rating($this->me)['data'];

    expect($data['me'])->toBe(['sent' => 2, 'unique_cars' => 1, 'received' => 0, 'place' => 1])
        ->and($data['hunters'])->toBe([[
            'place' => 1,
            'unique_cars' => 1,
            'users_count' => 1,
            'is_mine' => true,
            'users' => [[
                'id' => $this->me->id,
                'name' => $this->me->name,
                'profile_image' => asset('storage/default/profile_picture.webp'),
            ]],
        ]])
        ->and($data['cars'])->toBe([[
            'place' => 1,
            'count' => 2,
            'cars_count' => 1,
            'is_mine' => false,
            'cars' => [[
                'id' => $car->id,
                'name' => 'TTS MK2',
                'license_plate' => 'QUATTRO',
                'image' => asset('storage/default/car.webp'),
                'user' => ['id' => $owner->id, 'name' => $owner->name],
            ]],
        ]])
        ->and(rating($owner)['data']['me'])->toBe(['sent' => 0, 'unique_cars' => 0, 'received' => 2, 'place' => null])
        ->and(rating($owner)['data']['cars'][0]['is_mine'])->toBeTrue();
});

it('ignores fa-fa to the own car everywhere', function () {
    faFa($this->me, topCar($this->me));

    $data = rating($this->me)['data'];

    expect($data['me'])->toBe(['sent' => 0, 'unique_cars' => 0, 'received' => 0, 'place' => null])
        ->and($data['hunters'])->toBe([])
        ->and($data['cars'])->toBe([]);
});

it('keeps a deleted car for the hunter only, and fa-fa to a sold car for the former owner', function () {
    [$seller, $buyer] = User::factory()->count(2)->create();
    [$deleted, $sold] = [topCar(), topCar($seller)];
    faFa($this->me, $deleted);
    faFa($this->me, $sold);
    faFa($this->me, $sold);
    $deleted->delete();
    $sold->update(['user_id' => $buyer->id]);
    faFa($this->me, $sold);

    $data = rating($this->me)['data'];

    expect($data['me'])->toMatchArray(['sent' => 4, 'unique_cars' => 3])
        ->and($data['cars'])->toHaveCount(1)
        ->and($data['cars'][0]['count'])->toBe(1)
        ->and($data['cars'][0]['cars'][0]['user']['id'])->toBe($buyer->id)
        ->and(rating($seller)['data']['me']['received'])->toBe(2)
        ->and(rating($buyer)['data']['me']['received'])->toBe(1);
});

it('shares places between equals and lists at most three of them', function () {
    $leader = User::factory()->create();
    catchNewCars($leader, 5);
    $equal = User::factory()->count(4)->create();
    $equal->each(fn (User $user) => catchNewCars($user, 3));
    catchNewCars(User::factory()->create(), 2);
    catchNewCars($this->me, 1);

    $data = rating($this->me)['data'];

    expect(array_column($data['hunters'], 'place'))->toBe([1, 2, 3])
        ->and(array_column($data['hunters'], 'users_count'))->toBe([1, 4, 1])
        ->and(array_column($data['hunters'][1]['users'], 'id'))->toBe($equal->take(3)->pluck('id')->all())
        ->and($data['me']['place'])->toBe(4)
        ->and(array_column($data['hunters'], 'is_mine'))->toBe([false, false, false])
        // Fourth on the shared place: not listed, but marked.
        ->and(array_column(rating($equal->last())['data']['hunters'], 'is_mine'))->toBe([false, true, false]);
});

it('marks the place of my car even when the car is not listed', function () {
    $hunter = User::factory()->create();
    catchNewCars($hunter, 3);
    $mine = topCar($this->me);
    faFa($hunter, $mine);

    $place = rating($this->me)['data']['cars'][0];

    expect($place['cars_count'])->toBe(4)
        ->and(array_column($place['cars'], 'id'))->not->toContain($mine->id)
        ->and($place['is_mine'])->toBeTrue();
});

it('gives no places to members who left the club', function () {
    [$left, $second] = User::factory()->count(2)->create();
    catchNewCars($left, 3);
    catchNewCars($second, 2);
    $carOfLeft = topCar($left);
    faFa($second, $carOfLeft);
    $left->setAsActive(false);

    $data = rating($second)['data'];

    expect($data['me'])->toBe(['sent' => 3, 'unique_cars' => 3, 'received' => 0, 'place' => 1])
        ->and($data['hunters'])->toHaveCount(1)
        ->and(array_column(rating($second, '/cars')['data'], 'car'))->each(
            fn ($car) => $car->id->not->toBe($carOfLeft->id)
        );
});

it('starts the month at midnight in Kyiv in any application time zone', function (string $timezone) {
    config(['app.timezone' => $timezone]);
    $this->travelTo(Carbon::parse('2026-11-01 01:00:00', 'Europe/Kyiv'));
    $stored = fn (string $kyiv) => Carbon::parse($kyiv, 'Europe/Kyiv')->setTimezone($timezone)->format('Y-m-d H:i:s');
    faFa($this->me, topCar(), $stored('2026-10-31 23:30:00'));
    faFa($this->me, topCar(), $stored('2026-11-01 00:30:00'));

    expect(rating($this->me)['data']['me']['sent'])->toBe(1)
        ->and(rating($this->me, query: 'period=all')['data']['me']['sent'])->toBe(2);
})->with(['Europe/Kyiv', 'UTC']);

it('gives every hunter of a long list exactly once', function () {
    $hunters = User::factory()->count(100)->create();
    $cars = [topCar(), topCar(), topCar()];
    $hunters->each(function (User $hunter, int $index) use ($cars) {
        foreach (array_slice($cars, 0, $index % 3 + 1) as $car) {
            faFa($hunter, $car);
        }
    });

    $pages = collect(range(1, 5))->map(fn (int $page) => rating($this->me, '/hunters', "page=$page"));
    $rows = $pages->flatMap(fn (array $page) => $page['data']);

    expect($pages->map(fn (array $page) => count($page['data']))->all())->toBe([20, 20, 20, 20, 20])
        ->and($pages[1]['meta'])->toMatchArray(['current_page' => 2, 'last_page' => 5, 'total' => 100])
        ->and($rows->pluck('user.id')->sort()->values()->all())->toBe($hunters->pluck('id')->all())
        ->and($rows->pluck('place')->unique()->values()->all())->toBe([1, 2, 3])
        ->and($rows->pluck('place')->all())->toBe($rows->pluck('place')->sort()->values()->all())
        ->and(rating($this->me, '/hunters', 'page=6'))->toMatchArray(['data' => []]);
});

it('orders equal hunters by all fa-fa, then by the time of the last new car, then by id', function () {
    [$sameTimeA, $sameTimeB, $earlier, $moreFaFa] = User::factory()->count(4)->create();
    [$first, $second] = [topCar(), topCar()];

    foreach ([$sameTimeA, $sameTimeB] as $hunter) {
        faFa($hunter, $first, '2026-11-02 10:00:00');
        faFa($hunter, $second, '2026-11-09 10:00:00');
        faFa($hunter, $second, '2026-11-09 11:00:00');
    }

    faFa($earlier, $first, '2026-11-02 10:00:00');
    faFa($earlier, $second, '2026-11-08 10:00:00');
    // A repeated car later does not move the time of the last new one.
    faFa($earlier, $first, '2026-11-15 10:00:00');
    faFa($moreFaFa, $first, '2026-11-16 10:00:00');
    faFa($moreFaFa, $second, '2026-11-16 10:00:00');
    faFa($moreFaFa, $second, '2026-11-16 10:00:00');
    faFa($moreFaFa, $second, '2026-11-16 10:00:00');

    $rows = rating($this->me, '/hunters')['data'];

    expect(array_column(array_column($rows, 'user'), 'id'))
        ->toBe([$moreFaFa->id, $earlier->id, $sameTimeA->id, $sameTimeB->id])
        ->and(array_column($rows, 'place'))->toBe([1, 1, 1, 1])
        ->and(array_column($rows, 'total'))->toBe([4, 3, 3, 3])
        ->and(array_column($rows, 'unique_cars'))->toBe([2, 2, 2, 2]);
});

it('orders equal cars by the time of the last fa-fa and shows the owner', function () {
    $hunter = User::factory()->create();
    [$late, $early, $top] = [topCar(), topCar(), topCar()];
    faFa($hunter, $late, '2026-11-12 10:00:00');
    faFa($hunter, $early, '2026-11-11 10:00:00');
    faFa($hunter, $top, '2026-11-13 10:00:00');
    faFa($hunter, $top, '2026-11-14 10:00:00');

    $response = rating($this->me, '/cars');

    expect(array_column(array_column($response['data'], 'car'), 'id'))->toBe([$top->id, $early->id, $late->id])
        ->and(array_column($response['data'], 'place'))->toBe([1, 2, 2])
        ->and($response['data'][0])->toBe([
            'place' => 1,
            'car' => [
                'id' => $top->id,
                'name' => 'TTS MK2',
                'license_plate' => $top->license_plate,
                'image' => asset('storage/default/car.webp'),
            ],
            'user' => ['id' => $top->user_id, 'name' => $top->user->name],
            'count' => 2,
        ])
        ->and($response['meta'])->toMatchArray(['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 3]);
});

it('refuses a wrong page number instead of failing', function (string $page) {
    $this->actingAs($this->me, 'sanctum')->getJson("/api/mention/stats/hunters?page=$page")->assertUnprocessable();
})->with(['0', 'abc', '9223372036854775807']);

it('refuses guests and unknown periods', function (string $path) {
    $this->getJson("/api/mention/stats$path")->assertUnauthorized();
    $this->actingAs($this->me, 'sanctum')->getJson("/api/mention/stats$path?period=week")->assertUnprocessable();
})->with(['', '/hunters', '/cars']);
