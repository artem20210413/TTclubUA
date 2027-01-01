<?php

use App\Models\Car;
use App\Models\CarGene;
use App\Models\CarModel;
use App\Models\City;
use App\Models\Color;
use App\Models\User;

beforeEach(function () {
    $this->mk1 = CarGene::query()->forceCreate(['name' => 'MK1'])->id;
    $this->mk2 = CarGene::query()->forceCreate(['name' => 'MK2'])->id;
    $this->tt = CarModel::query()->forceCreate(['name' => 'TT'])->id;
    $this->tts = CarModel::query()->forceCreate(['name' => 'TTS'])->id;
    $this->red = Color::query()->create(['name' => 'Червоний', 'hex' => '#ff0000'])->id;
    $this->black = Color::query()->create(['name' => 'Чорний', 'hex' => '#000000'])->id;

    $this->kyiv = City::factory()->create(['name' => 'Київ']);
    $this->lviv = City::factory()->create(['name' => 'Львів']);

    $this->actingAs(User::factory()->create());
});

function searchableCar(string $plate, array $attributes = [], ?City $city = null): Car
{
    $owner = User::factory()->create();
    $owner->cities()->attach($city ?? test()->kyiv);

    return Car::query()->forceCreate([
        'user_id' => $owner->id,
        'gene_id' => test()->mk1,
        'model_id' => test()->tt,
        'color_id' => test()->red,
        'license_plate' => $plate,
        ...$attributes,
    ]);
}

function foundCarIds(array $params): array
{
    return test()->getJson('/api/car/search?'.http_build_query($params))
        ->assertOk()
        ->json('data.*.id');
}

test('the text search and every filter narrow the result together', function (string $param, Closure $value, Closure $other) {
    $match = searchableCar('KA7701AA');
    $other();                                   // the plate matches, the filter does not
    searchableCar('BC1234BC');                  // the filter matches, the plate does not

    expect(foundCarIds(['search' => '77', $param => $value()]))->toBe([$match->id]);
})->with([
    'generation' => ['gene_ids', fn () => test()->mk1, fn () => searchableCar('KA7702AA', ['gene_id' => test()->mk2])],
    'model' => ['model_ids', fn () => test()->tt, fn () => searchableCar('KA7702AA', ['model_id' => test()->tts])],
    'color' => ['color_ids', fn () => test()->red, fn () => searchableCar('KA7702AA', ['color_id' => test()->black])],
    'city' => ['city', fn () => 'Київ', fn () => searchableCar('KA7702AA', [], test()->lviv)],
]);

test('a personalized plate is found by text and still respects the filter', function () {
    $match = searchableCar('KA0001AA', ['personalized_license_plate' => 'TURBO77']);
    searchableCar('KA0002AA', ['personalized_license_plate' => 'TURBO78', 'gene_id' => $this->mk2]);

    expect(foundCarIds(['search' => 'turbo', 'gene_ids' => $this->mk1]))->toBe([$match->id]);
});

test('the text search without filters looks in both plates', function () {
    $plate = searchableCar('KA7701AA');
    $personalized = searchableCar('KA0001AA', ['personalized_license_plate' => 'TURBO77']);
    searchableCar('BC1234BC');

    expect(foundCarIds(['search' => '77']))->toEqualCanonicalizing([$plate->id, $personalized->id]);
});

test('pages do not overlap when cars were created at the same moment', function () {
    $ids = collect(range(1, 20))
        ->map(fn (int $i) => searchableCar(sprintf('KA%04dAA', $i), ['created_at' => '2026-01-01 12:00:00'])->id);

    $pages = [...foundCarIds(['search' => 'KA', 'page' => 1]), ...foundCarIds(['search' => 'KA', 'page' => 2])];

    expect($pages)->toBe($ids->reverse()->values()->all());
});
