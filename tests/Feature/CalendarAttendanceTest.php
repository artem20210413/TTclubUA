<?php

use App\Models\EventAttendee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo(now()->setDate(2027, 3, 1)->setTime(10, 0));
    $this->member = User::factory()->create(['birth_date' => '1990-03-20']);
    $this->actingAs($this->member);
});

test('calendar event items carry the attendance fields, birthday items do not', function () {
    $attended = clubMeeting(['event_date' => '2027-03-10 19:00:00']);
    $other = clubMeeting(['event_date' => '2027-03-15 19:00:00']);
    EventAttendee::query()->create(['event_id' => $attended->id, 'user_id' => $this->member->id]);
    EventAttendee::query()->create(['event_id' => $attended->id, 'user_id' => User::factory()->create()->id]);

    $items = collect($this->getJson('/api/calendar?month=2027-03')->assertOk()->json('data'));

    $first = $items->firstWhere('model_id', $attended->id);
    $second = $items->firstWhere('model_id', $other->id);
    $birthday = $items->firstWhere('type', 'birthday');

    expect($first['attendees_count'])->toBe(2)
        ->and($first['is_attending'])->toBeTrue()
        ->and($second['attendees_count'])->toBe(0)
        ->and($second['is_attending'])->toBeFalse()
        ->and($birthday)->not->toHaveKey('attendees_count')
        ->and($birthday)->not->toHaveKey('is_attending');
});

test('the number of queries does not grow with the number of meetings in the month', function () {
    $countQueries = function (string $month): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/calendar?month={$month}")->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    clubMeeting(['event_date' => '2027-04-10 19:00:00']);
    foreach (range(1, 6) as $day) {
        clubMeeting(['event_date' => "2027-05-0{$day} 19:00:00"]);
    }
    worldEvent(['event_date' => '2027-05-08 19:00:00']);

    expect($countQueries('2027-05'))->toBe($countQueries('2027-04'));
});
