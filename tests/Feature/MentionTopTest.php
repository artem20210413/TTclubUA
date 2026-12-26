<?php

use App\Eloquent\MentionEloquent;
use App\Jobs\GenerateAndSendStatsJob;
use App\Models\Car;
use App\Models\CarGene;
use App\Models\CarModel;
use App\Models\Mention;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Telegram\Bot\Api;

function topCar(?User $owner = null): Car
{
    static $number = 1000;
    $number++;

    return Car::query()->forceCreate([
        'user_id' => ($owner ?? User::factory()->create())->id,
        'gene_id' => (CarGene::query()->first() ?? CarGene::query()->forceCreate(['name' => 'MK2']))->id,
        'model_id' => (CarModel::query()->first() ?? CarModel::query()->forceCreate(['name' => 'TTS']))->id,
        'license_plate' => "AA{$number}AA",
        'vin_code' => "VIN$number",
    ]);
}

/** Records are made without events: a push is not needed here. */
function faFa(User $hunter, Car $car, string $at = '2026-11-10 12:00:00'): Mention
{
    return Mention::withoutEvents(fn () => Mention::query()->forceCreate([
        'owner_id' => $hunter->id,
        'caught_user_id' => $car->user_id,
        'car_id' => $car->id,
        'car_snapshot' => $car->toArray(),
        'created_at' => $at,
    ]));
}

/** @return array<int, array{int, int}> user id => [different cars, all fa-fa] */
function topHunters(): array
{
    return MentionEloquent::getTopHunters(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')->endOfDay())
        ->mapWithKeys(fn (User $user) => [$user->id => [$user->unique_cars_count, $user->total_mentions_count]])
        ->all();
}

/** @return array<int, int> car id => fa-fa */
function topCars(int $limit = 3): array
{
    return MentionEloquent::getTopCars(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')->endOfDay(), $limit)
        ->mapWithKeys(fn (Car $car) => [$car->id => $car->mentions_count])
        ->all();
}

it('does not count fa-fa to the own car in both tops, but keeps it in the totals', function () {
    [$hunter, $selfish] = User::factory()->count(2)->create();
    $car = topCar();
    $ownCar = topCar($selfish);
    faFa($hunter, $car);
    faFa($selfish, $ownCar);
    faFa($selfish, $ownCar);

    expect(topHunters())->toBe([$hunter->id => [1, 1]])
        ->and(topCars())->toBe([$car->id => 1])
        ->and(MentionEloquent::getTotalMentions(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30')))->toBe(3)
        ->and(Mention::count())->toBe(3);
});

it('counts a mention without a caught member', function () {
    $hunter = User::factory()->create();
    $car = topCar();
    faFa($hunter, $car)->forceFill(['caught_user_id' => null])->save();

    expect(topHunters())->toBe([$hunter->id => [1, 1]])
        ->and(topCars())->toBe([$car->id => 1]);
});

it('counts deleted cars for the hunter, but not in the top of cars', function () {
    $hunter = User::factory()->create();
    [$first, $second, $alive] = [topCar(), topCar(), topCar()];
    faFa($hunter, $first);
    faFa($hunter, $first);
    faFa($hunter, $second);
    faFa($hunter, $alive);
    $first->delete();
    $second->delete();

    expect(Mention::whereNull('car_id')->count())->toBe(3)
        ->and(topHunters())->toBe([$hunter->id => [3, 4]])
        ->and(topCars(1))->toBe([$alive->id => 1]);
});

it('treats the same car with a new owner as another car', function () {
    $hunter = User::factory()->create();
    [$car, $other] = [topCar(), topCar()];
    faFa($hunter, $car);
    faFa($hunter, $car);
    faFa($hunter, $other);
    faFa($hunter, $other);
    $car->update(['user_id' => User::factory()->create()->id]);
    faFa($hunter, $car);

    expect(topHunters())->toBe([$hunter->id => [3, 5]])
        ->and(topCars())->toBe([$other->id => 2, $car->id => 1]);
});

it('tells the system errors chat when the monthly report fails, also on a TypeError', function () {
    Queue::fake();
    config(['telegram.chats.system_errors' => 'errors-chat']);
    $api = Mockery::mock(Api::class);
    app()->instance(Api::class, $api);
    $api->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat' && str_contains($params['text'], 'bad &lt;type&gt;'))
        ->andReturn([]);
    Mention::retrieved(fn () => throw new TypeError('bad <type>'));
    $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
    faFa(User::factory()->create(), topCar());

    $this->artisan('tg:send-stats-mention')->assertSuccessful();

    Queue::assertNotPushed(GenerateAndSendStatsJob::class);
});

it('queues the monthly report without alerts when all is well', function () {
    Queue::fake();
    $api = Mockery::mock(Api::class);
    app()->instance(Api::class, $api);
    $api->shouldNotReceive('sendMessage');
    $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));
    faFa(User::factory()->create(), topCar());

    $this->artisan('tg:send-stats-mention')->assertSuccessful();

    Queue::assertPushed(GenerateAndSendStatsJob::class, 1);
});
