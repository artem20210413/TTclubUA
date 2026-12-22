<?php

use App\Enum\EnumTypeMedia;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

function birthdayMember(?string $birthDate, array $attributes = []): User
{
    return User::factory()->create(array_merge(['birth_date' => $birthDate], $attributes));
}

/**
 * Freezes "now" at noon of the given date and logs in a member without a birthday,
 * so the viewer never shows up in the list.
 */
function birthdaysAt(string $date): void
{
    test()->travelTo(Carbon::parse($date.' 12:00:00'));
    test()->actingAs(birthdayMember(null));
}

function birthdayItems(): array
{
    return test()->getJson('/api/home/birthdays')->assertOk()->json('data.items');
}

it('lists members with a birthday today and in 6 days, nearest first, but not in 7 days or yesterday', function () {
    birthdaysAt('2026-06-10');
    $today = birthdayMember('1990-06-10');
    $inSix = birthdayMember('1985-06-16');
    birthdayMember('1985-06-17');
    birthdayMember('1985-06-09');

    $items = birthdayItems();

    expect(array_column($items, 'id'))->toBe([$today->id, $inSix->id])
        ->and($items[0])->toMatchArray(['birthday' => '10.06', 'days_until' => 0, 'is_today' => true])
        ->and($items[1])->toMatchArray(['birthday' => '16.06', 'days_until' => 6, 'is_today' => false]);
});

it('orders members with the same birthday by name', function () {
    birthdaysAt('2026-06-10');
    birthdayMember('1990-06-12', ['name' => 'Богдан']);
    birthdayMember('1991-06-12', ['name' => 'Андрій']);
    birthdayMember('1992-06-11', ['name' => 'Віктор']);

    expect(array_column(birthdayItems(), 'name'))->toBe(['Віктор', 'Андрій', 'Богдан']);
});

it('skips inactive members, non-TT members and members without a birth date', function () {
    birthdaysAt('2026-06-10');
    $member = birthdayMember('1990-06-11');
    birthdayMember('1990-06-11', ['active' => false]);
    birthdayMember('1990-06-11', ['is_tt' => false]);

    expect(array_column(birthdayItems(), 'id'))->toBe([$member->id]);
});

it('returns only the public fields, with the default avatar when there is no photo', function () {
    birthdaysAt('2026-06-10');
    $member = birthdayMember('1990-06-12', [
        'name' => 'Соня',
        'phone' => '+380501112233',
        'email' => 'sonia@example.com',
        'mail_address' => 'Київ, відділення 5',
    ]);

    $response = $this->getJson('/api/home/birthdays')->assertOk();

    expect($response->json('data.days'))->toBe(7)
        ->and($response->json('data.total'))->toBe(1)
        ->and($response->json('data.items.0'))->toBe([
            'id' => $member->id,
            'name' => 'Соня',
            'profile_image' => asset('storage/default/'.EnumTypeMedia::PROFILE_PICTURE->value.'.webp'),
            'birthday' => '12.06',
            'days_until' => 2,
            'is_today' => false,
            'has_app_login' => false,
        ]);
    expect($response->getContent())
        ->not->toContain('+380501112233')
        ->not->toContain('sonia@example.com')
        ->not->toContain('1990-06-12');
});

it('returns the profile photo URL and loads all avatars in one query', function () {
    Storage::fake('public');
    birthdaysAt('2026-06-10');
    $first = birthdayMember('1990-06-11');
    $second = birthdayMember('1990-06-12');
    foreach ([$first, $second] as $member) {
        $member->addMedia(UploadedFile::fake()->image('avatar.jpg'))->toMediaCollection(EnumTypeMedia::PROFILE_PICTURE->value);
    }

    DB::enableQueryLog();
    $items = birthdayItems();
    $mediaQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], '`media`'));

    expect($items[0]['profile_image'])->toBe($first->getFirstMediaUrl(EnumTypeMedia::PROFILE_PICTURE->value))
        ->and($items[1]['profile_image'])->toBe($second->getFirstMediaUrl(EnumTypeMedia::PROFILE_PICTURE->value))
        ->and($items[0]['profile_image'])->not->toContain('storage/default/')
        ->and($mediaQueries)->toHaveCount(1);
});

it('returns an empty list when nobody has a birthday this week', function () {
    birthdaysAt('2026-06-10');
    birthdayMember('1990-08-01');

    $this->getJson('/api/home/birthdays')
        ->assertOk()
        ->assertExactJson(['message' => null, 'data' => ['days' => 7, 'total' => 0, 'items' => []]]);
});

it('returns at most 50 items but reports the full total', function () {
    birthdaysAt('2026-06-10');
    User::factory()->count(51)->create(['birth_date' => '1990-06-11']);

    $response = $this->getJson('/api/home/birthdays')->assertOk();

    expect($response->json('data.total'))->toBe(51)
        ->and($response->json('data.items'))->toHaveCount(50);
});

it('requires authentication', function () {
    $this->getJson('/api/home/birthdays')->assertUnauthorized();
});

it('keeps the old homepage data endpoint working with the fixed 7-day window', function () {
    birthdaysAt('2026-06-10');
    $inSix = birthdayMember('1985-06-16');
    $inSeven = birthdayMember('1985-06-17');

    $ids = array_column($this->getJson('/api/homepage-data')->assertOk()->json('data.birthdays_next_week'), 'id');

    expect($ids)->toContain($inSix->id)->not->toContain($inSeven->id);
});

it('uses the Kyiv date, so just after midnight in Kyiv it is already the new day', function () {
    test()->travelTo(Carbon::parse('2026-06-09 21:30:00', 'UTC')); // 00:30 on 10.06 in Kyiv
    test()->actingAs(birthdayMember(null));
    birthdayMember('1990-06-10');

    expect(birthdayItems())->toHaveCount(1)->sequence(
        fn ($item) => $item->toMatchArray(['birthday' => '10.06', 'days_until' => 0, 'is_today' => true]),
    );
});

it('lists early January birthdays at the end of December, after the December ones', function () {
    birthdaysAt('2026-12-28');
    $january = birthdayMember('1990-01-02');
    $december = birthdayMember('1990-12-30');
    birthdayMember('1990-01-04');

    $items = birthdayItems();

    expect(array_column($items, 'id'))->toBe([$december->id, $january->id])
        ->and($items[0])->toMatchArray(['birthday' => '30.12', 'days_until' => 2])
        ->and($items[1])->toMatchArray(['birthday' => '02.01', 'days_until' => 5]);
});

it('counts 1 January as tomorrow on 31 December', function () {
    birthdaysAt('2026-12-31');
    birthdayMember('1990-01-01');

    expect(birthdayItems())->toHaveCount(1)->sequence(
        fn ($item) => $item->toMatchArray(['birthday' => '01.01', 'days_until' => 1, 'is_today' => false]),
    );
});

it('celebrates 29 February on 1 March in a non-leap year', function () {
    birthdaysAt('2027-02-26');
    birthdayMember('2000-02-29');

    expect(birthdayItems())->toHaveCount(1)->sequence(
        fn ($item) => $item->toMatchArray(['birthday' => '01.03', 'days_until' => 3, 'is_today' => false]),
    );
});

it('shows a 29 February birthday as today on 1 March of a non-leap year', function () {
    birthdaysAt('2027-03-01');
    birthdayMember('2000-02-29');

    expect(birthdayItems())->toHaveCount(1)->sequence(
        fn ($item) => $item->toMatchArray(['birthday' => '01.03', 'days_until' => 0, 'is_today' => true]),
    );
});

it('keeps 29 February in a leap year', function () {
    birthdaysAt('2028-02-26');
    birthdayMember('2000-02-29');

    expect(birthdayItems())->toHaveCount(1)->sequence(
        fn ($item) => $item->toMatchArray(['birthday' => '29.02', 'days_until' => 3, 'is_today' => false]),
    );
});
