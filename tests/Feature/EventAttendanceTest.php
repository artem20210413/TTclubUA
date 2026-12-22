<?php

use App\Models\EventAttendee;
use App\Models\User;

beforeEach(function () {
    $this->member = User::factory()->create();
    $this->actingAs($this->member);
});

// --- US1: sign up and leave ---

test('a member signs up for a future club meeting', function () {
    $meeting = clubMeeting();

    $this->postJson("/api/event/{$meeting->id}/attend")
        ->assertOk()
        ->assertJsonPath('data.is_attending', true)
        ->assertJsonPath('data.attendees_count', 1);

    expect(EventAttendee::query()->where('event_id', $meeting->id)->where('user_id', $this->member->id)->count())->toBe(1);
});

test('signing up twice keeps one mark and gives the same answer', function () {
    $meeting = clubMeeting();

    $this->postJson("/api/event/{$meeting->id}/attend")->assertOk();
    $this->postJson("/api/event/{$meeting->id}/attend")
        ->assertOk()
        ->assertJsonPath('data.is_attending', true)
        ->assertJsonPath('data.attendees_count', 1);

    expect(EventAttendee::query()->count())->toBe(1);
});

test('closed meetings refuse the sign-up', function (string $case) {
    $event = match ($case) {
        'world event' => worldEvent(),
        'inactive meeting' => clubMeeting(['active' => false]),
        'past meeting' => clubMeeting(['event_date' => now()->subHour()]),
        'meeting without a date' => clubMeeting(['event_date' => null]),
    };

    $this->postJson("/api/event/{$event->id}/attend")
        ->assertStatus(409)
        ->assertJsonPath('message', 'Реєстрацію на цю подію закрито');

    expect(EventAttendee::query()->count())->toBe(0);
})->with(['world event', 'inactive meeting', 'past meeting', 'meeting without a date']);

test('a member leaves a meeting before it starts, and leaving again is not an error', function () {
    $meeting = clubMeeting();
    $this->postJson("/api/event/{$meeting->id}/attend")->assertOk();

    $this->deleteJson("/api/event/{$meeting->id}/attend")
        ->assertOk()
        ->assertJsonPath('data.is_attending', false)
        ->assertJsonPath('data.attendees_count', 0);

    $this->deleteJson("/api/event/{$meeting->id}/attend")
        ->assertOk()
        ->assertJsonPath('data.attendees_count', 0);
});

test('the mark cannot be removed after the meeting has started', function () {
    $meeting = clubMeeting(['event_date' => now()->addHour()]);
    $this->postJson("/api/event/{$meeting->id}/attend")->assertOk();

    $this->travel(2)->hours();

    $this->deleteJson("/api/event/{$meeting->id}/attend")
        ->assertStatus(409)
        ->assertJsonPath('message', 'Подія вже почалася — відмітку не можна зняти.');

    expect(EventAttendee::query()->count())->toBe(1);
});

test('an unknown meeting answers 404', function () {
    $this->postJson('/api/event/999999/attend')->assertNotFound();
});

test('the meeting list carries the attendance fields', function () {
    $meeting = clubMeeting();
    $other = User::factory()->create();
    EventAttendee::query()->create(['event_id' => $meeting->id, 'user_id' => $other->id]);
    EventAttendee::query()->create(['event_id' => $meeting->id, 'user_id' => $this->member->id]);

    $item = collect($this->getJson('/api/event')->assertOk()->json('data'))->firstWhere('id', $meeting->id);

    expect($item['attendees_count'])->toBe(2)
        ->and($item['is_attending'])->toBeTrue();
});

// --- US2: who is going ---

test('the attendee list shows name and avatar only, earliest sign-up first', function () {
    $meeting = clubMeeting();
    $first = User::factory()->create(['name' => 'Перший']);
    $second = User::factory()->create(['name' => 'Другий']);
    $third = User::factory()->create(['name' => 'Третій']);
    foreach ([$first, $second, $third] as $user) {
        EventAttendee::query()->create(['event_id' => $meeting->id, 'user_id' => $user->id]);
        $this->travel(1)->minutes();
    }

    $response = $this->getJson("/api/event/{$meeting->id}/attendees")->assertOk();

    expect(collect($response->json('data'))->pluck('name')->all())->toBe(['Перший', 'Другий', 'Третій'])
        ->and(array_keys($response->json('data.0')))->toEqualCanonicalizing(['id', 'name', 'profile_image'])
        ->and($response->json('meta.per_page'))->toBe(20);
});

test('the attendee page size is capped at 50', function () {
    $meeting = clubMeeting();

    $this->getJson("/api/event/{$meeting->id}/attendees?per_page=500")
        ->assertOk()
        ->assertJsonPath('meta.per_page', 50);
});

test('a meeting nobody signed up for has an empty attendee list', function () {
    $meeting = clubMeeting();

    $this->getJson("/api/event/{$meeting->id}/attendees")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

// --- US5: one meeting and the next meeting ---

test('a single meeting comes with the attendance fields, inactive ones too', function () {
    $meeting = clubMeeting();
    EventAttendee::query()->create(['event_id' => $meeting->id, 'user_id' => $this->member->id]);
    $inactive = clubMeeting(['active' => false]);

    $this->getJson("/api/event/{$meeting->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $meeting->id)
        ->assertJsonPath('data.attendees_count', 1)
        ->assertJsonPath('data.is_attending', true);

    $this->getJson("/api/event/{$inactive->id}")
        ->assertOk()
        ->assertJsonPath('data.is_attending', false);

    $this->getJson('/api/event/999999')->assertNotFound();
});

test('next returns the earliest active future club meeting', function () {
    clubMeeting(['event_date' => now()->subDay(), 'title' => 'Минула']);
    worldEvent(['event_date' => now()->addHour(), 'title' => 'Світова']);
    clubMeeting(['event_date' => now()->addDays(10), 'title' => 'Пізніша']);
    $nearest = clubMeeting(['event_date' => now()->addDays(2), 'title' => 'Найближча']);
    clubMeeting(['event_date' => now()->addDay(), 'title' => 'Неактивна', 'active' => false]);

    $this->getJson('/api/event/next')
        ->assertOk()
        ->assertJsonPath('data.id', $nearest->id)
        ->assertJsonPath('data.attendees_count', 0)
        ->assertJsonPath('data.is_attending', false);
});

test('next is empty when there is no upcoming club meeting', function () {
    worldEvent();

    $this->getJson('/api/event/next')
        ->assertOk()
        ->assertJsonPath('data', null);
});

test('the event types route still works next to the numeric event routes', function () {
    $this->getJson('/api/event/type')->assertOk();
});
