<?php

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

function something()
{
    // ..
}

/**
 * An active TT Club meeting (event type alias event_ttclubua) three days ahead, unless overridden.
 */
function clubMeeting(array $attributes = []): App\Models\Event
{
    $type = App\Models\EventType::query()->where('alias', App\Models\EventType::CLUB_ALIAS)->first()
        ?? App\Models\EventType::query()->forceCreate(['name' => 'Події TT Club UA', 'alias' => App\Models\EventType::CLUB_ALIAS, 'sort' => 1]);

    return App\Models\Event::query()->forceCreate(array_merge([
        'event_type_id' => $type->id,
        'title' => 'Зустріч клубу',
        'description' => 'Опис зустрічі',
        'place' => 'Київ',
        'event_date' => now()->addDays(3)->setTime(19, 0),
        'active' => true,
    ], $attributes));
}

/**
 * An active world event (event type alias event_world), not a club meeting.
 */
function worldEvent(array $attributes = []): App\Models\Event
{
    $type = App\Models\EventType::query()->where('alias', 'event_world')->first()
        ?? App\Models\EventType::query()->forceCreate(['name' => 'Події світу', 'alias' => 'event_world', 'sort' => 2]);

    return App\Models\Event::query()->forceCreate(array_merge([
        'event_type_id' => $type->id,
        'title' => 'Світова подія',
        'description' => 'Опис події',
        'place' => 'Мюнхен',
        'event_date' => now()->addDays(3)->setTime(19, 0),
        'active' => true,
    ], $attributes));
}
