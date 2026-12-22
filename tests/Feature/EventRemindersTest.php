<?php

use App\Enum\NotificationsPushType;
use App\Jobs\SendSingleFcmPushJob;
use App\Models\EventAttendee;
use App\Models\FcmToken;
use App\Models\Notification as AppNotification;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config(['events.reminders_enabled' => true]);
    $this->member = User::factory()->create();
    FcmToken::query()->create(['user_id' => $this->member->id, 'token' => 'tok-r', 'platform' => 'ios', 'active' => true]);
});

function kyiv(string $dateTime): Carbon
{
    return Carbon::parse($dateTime, config('app.timezone'));
}

/** Sign the member up at a given moment. */
function signUpAt($test, $meeting, User $user, Carbon $at): void
{
    $test->travelTo($at);
    EventAttendee::query()->create(['event_id' => $meeting->id, 'user_id' => $user->id]);
}

function runRemindersAt($test, Carbon $at): void
{
    $test->travelTo($at);
    $test->artisan('events:remind-attendees')->assertSuccessful();
}

function remindersOf(User $user, string $kind)
{
    return AppNotification::query()
        ->where('user_id', $user->id)
        ->where('type', NotificationsPushType::EVENT)
        ->where('data->kind', $kind)
        ->get();
}

test('a member signed up early gets one day and one hour reminder, never twice', function () {
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 19:00'), 'title' => 'Зустріч на Трухановому']);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-11 10:00'));

    runRemindersAt($this, kyiv('2027-01-11 19:05'));
    runRemindersAt($this, kyiv('2027-01-11 19:20'));

    $day = remindersOf($this->member, 'reminder_day');
    expect($day)->toHaveCount(1)
        ->and($day->first()->data['event_id'])->toBe($meeting->id)
        ->and($day->first()->body)->toContain('Зустріч на Трухановому')
        ->and($day->first()->body)->toContain('завтра о 19:00');

    runRemindersAt($this, kyiv('2027-01-12 17:05'));
    runRemindersAt($this, kyiv('2027-01-12 17:20'));

    $hour = remindersOf($this->member, 'reminder_hour');
    expect($hour)->toHaveCount(1)
        ->and($hour->first()->body)->toContain('сьогодні о 19:00')
        ->and(remindersOf($this->member, 'reminder_day'))->toHaveCount(1);
});

test('a member who signed up 5 hours before gets only the hour reminder', function () {
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 19:00')]);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-12 14:00'));

    runRemindersAt($this, kyiv('2027-01-12 14:05'));
    runRemindersAt($this, kyiv('2027-01-12 17:05'));

    expect(remindersOf($this->member, 'reminder_day'))->toHaveCount(0)
        ->and(remindersOf($this->member, 'reminder_hour'))->toHaveCount(1);
});

test('a night reminder for a meeting before 08:00 is not sent', function () {
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 07:30')]);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-10 12:00'));

    runRemindersAt($this, kyiv('2027-01-12 05:35'));

    expect(remindersOf($this->member, 'reminder_hour'))->toHaveCount(0);
});

test('a night reminder for a meeting after 08:00 is recorded at once and pushed at 08:00', function () {
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 09:00')]);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-10 12:00'));

    runRemindersAt($this, kyiv('2027-01-12 07:05'));

    expect(remindersOf($this->member, 'reminder_hour'))->toHaveCount(1);
    Queue::assertPushed(SendSingleFcmPushJob::class, fn ($job) => $job->delay instanceof DateTimeInterface
        && $job->delay->format('Y-m-d H:i') === '2027-01-12 08:00');
});

test('switched-off reminders create nothing', function () {
    config(['events.reminders_enabled' => false]);
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 19:00')]);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-10 12:00'));

    runRemindersAt($this, kyiv('2027-01-12 17:05'));

    expect(AppNotification::query()->count())->toBe(0);
});

test('inactive meetings and world events get no reminders', function () {
    $inactive = clubMeeting(['event_date' => kyiv('2027-01-12 19:00'), 'active' => false]);
    $world = worldEvent(['event_date' => kyiv('2027-01-12 19:00')]);
    signUpAt($this, $inactive, $this->member, kyiv('2027-01-10 12:00'));
    EventAttendee::query()->create(['event_id' => $world->id, 'user_id' => $this->member->id]);

    runRemindersAt($this, kyiv('2027-01-12 17:05'));

    expect(AppNotification::query()->count())->toBe(0);
});

test('moving a meeting sends the reminders again for the new date', function () {
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 19:00')]);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-10 12:00'));
    runRemindersAt($this, kyiv('2027-01-12 17:05'));
    expect(remindersOf($this->member, 'reminder_hour'))->toHaveCount(1);

    $meeting->update(['event_date' => kyiv('2027-01-19 19:00')]);
    runRemindersAt($this, kyiv('2027-01-19 17:05'));

    expect(remindersOf($this->member, 'reminder_hour'))->toHaveCount(2);
});

test('a deactivated member gets no reminders', function () {
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 19:00')]);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-10 12:00'));
    $this->member->forceFill(['active' => 0])->save();

    runRemindersAt($this, kyiv('2027-01-12 17:05'));

    expect(AppNotification::query()->count())->toBe(0);
});

test('a small shift of the meeting after a reminder does not repeat it', function () {
    $meeting = clubMeeting(['event_date' => kyiv('2027-01-12 19:00')]);
    signUpAt($this, $meeting, $this->member, kyiv('2027-01-10 12:00'));
    runRemindersAt($this, kyiv('2027-01-12 17:05'));

    $this->travelTo(kyiv('2027-01-12 17:30'));
    $meeting->update(['event_date' => kyiv('2027-01-12 19:30')]);
    runRemindersAt($this, kyiv('2027-01-12 17:45'));

    expect(remindersOf($this->member, 'reminder_hour'))->toHaveCount(1);
});

test('the reminder check runs every 15 minutes', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains($event->command ?? '', 'events:remind-attendees'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('*/15 * * * *');
});
