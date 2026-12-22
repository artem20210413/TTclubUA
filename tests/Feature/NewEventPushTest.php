<?php

use App\Enum\NotificationsPushType;
use App\Jobs\SendNewEventPushJob;
use App\Jobs\SendSingleFcmPushJob;
use App\Models\FcmToken;
use App\Models\Notification as AppNotification;
use App\Models\User;
use App\Notifications\AdHocMessageNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Queue::fake();
    config(['events.new_event_enabled' => true]);
});

function eventOrganiser(): User
{
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('admin');

    return $admin;
}

function newEventNotifications(int $eventId)
{
    return AppNotification::query()
        ->where('type', NotificationsPushType::EVENT)
        ->where('data->event_id', $eventId)
        ->where('data->kind', 'new_event')
        ->get();
}

function meetingPayload(int $typeId, string $date): array
{
    return [
        'event_type_id' => $typeId,
        'title' => 'Нова зустріч',
        'description' => 'Опис',
        'place' => 'Київ',
        'event_date' => $date,
    ];
}

test('creating a club meeting queues the announcement', function () {
    $typeId = clubMeeting()->event_type_id;
    $this->actingAs(eventOrganiser());

    $id = $this->postJson('/api/event', meetingPayload($typeId, now()->addDays(5)->format('Y-m-d H:i:s')))
        ->assertOk()
        ->json('data.id');

    Queue::assertPushed(SendNewEventPushJob::class, fn ($job) => $job->eventId === $id);
});

test('world events, past meetings and a switched-off announcement queue nothing', function () {
    $clubTypeId = clubMeeting()->event_type_id;
    $worldTypeId = worldEvent()->event_type_id;
    $this->actingAs(eventOrganiser());

    $this->postJson('/api/event', meetingPayload($worldTypeId, now()->addDays(5)->format('Y-m-d H:i:s')))->assertOk();
    $this->postJson('/api/event', meetingPayload($clubTypeId, now()->subDay()->format('Y-m-d H:i:s')))->assertOk();
    config(['events.new_event_enabled' => false]);
    $this->postJson('/api/event', meetingPayload($clubTypeId, now()->addDays(5)->format('Y-m-d H:i:s')))->assertOk();

    Queue::assertNotPushed(SendNewEventPushJob::class);
});

test('editing a meeting does not announce it', function () {
    $meeting = clubMeeting();
    $this->actingAs(eventOrganiser());

    $this->putJson("/api/event/{$meeting->id}", ['title' => 'Нова назва', 'event_date' => now()->addDays(6)->format('Y-m-d H:i:s')])
        ->assertOk();

    Queue::assertNotPushed(SendNewEventPushJob::class);
});

test('every active member except the organiser gets one announcement, a retry adds none', function () {
    $organiser = User::factory()->create();
    $members = User::factory()->count(3)->create();
    $deactivated = User::factory()->create(['active' => 0]);
    $meeting = clubMeeting(['user_id' => $organiser->id, 'title' => 'Зустріч на Трухановому']);

    (new SendNewEventPushJob($meeting->id))->handle();
    (new SendNewEventPushJob($meeting->id))->handle();

    $notifications = newEventNotifications($meeting->id);
    expect($notifications)->toHaveCount(3)
        ->and($notifications->pluck('user_id')->sort()->values()->all())->toBe($members->pluck('id')->sort()->values()->all())
        ->and($notifications->pluck('user_id'))->not->toContain($organiser->id)
        ->and($notifications->pluck('user_id'))->not->toContain($deactivated->id)
        ->and($notifications->first()->body)->toContain('Зустріч на Трухановому');
});

test('a meeting created at night that starts before 08:00 is not announced', function () {
    User::factory()->count(2)->create();
    $this->travelTo(Carbon::parse('2027-01-10 23:00', config('app.timezone')));
    $meeting = clubMeeting(['event_date' => Carbon::parse('2027-01-11 07:00', config('app.timezone'))]);

    (new SendNewEventPushJob($meeting->id))->handle();

    expect(newEventNotifications($meeting->id))->toHaveCount(0);
});

test('a meeting created at night is announced at once in the app and pushed at 08:00', function () {
    $member = User::factory()->create();
    FcmToken::query()->create(['user_id' => $member->id, 'token' => 'tok-n', 'platform' => 'android', 'active' => true]);
    $this->travelTo(Carbon::parse('2027-01-10 23:00', config('app.timezone')));
    $meeting = clubMeeting(['event_date' => Carbon::parse('2027-01-13 19:00', config('app.timezone'))]);

    (new SendNewEventPushJob($meeting->id))->handle();

    expect(newEventNotifications($meeting->id)->where('user_id', $member->id))->toHaveCount(1);
    Queue::assertPushed(SendSingleFcmPushJob::class, fn ($job) => $job->delay instanceof DateTimeInterface
        && $job->delay->format('Y-m-d H:i') === '2027-01-11 08:00');
});

test('the job does nothing when announcements are switched off by the time it runs', function () {
    User::factory()->count(2)->create();
    $meeting = clubMeeting();
    config(['events.new_event_enabled' => false]);

    (new SendNewEventPushJob($meeting->id))->handle();

    expect(newEventNotifications($meeting->id))->toHaveCount(0);
});

test('a finally failed announcement is reported to the system-errors chat', function () {
    Notification::fake();
    config(['telegram.chats.system_errors' => 'errors-chat']);

    (new SendNewEventPushJob(42))->failed(new RuntimeException('FCM down'));

    Notification::assertSentOnDemand(AdHocMessageNotification::class,
        fn ($notification) => str_contains($notification->toTelegram(null)->text, '#42'));
});
