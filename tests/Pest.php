<?php

use App\Models\Car;
use App\Models\CarGene;
use App\Models\CarModel;
use App\Models\Mention;
use App\Models\User;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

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
