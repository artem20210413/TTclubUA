<?php

use App\Enum\NotificationsPushType;
use App\Jobs\SendSingleFcmPushJob;
use App\Models\FcmToken;
use App\Models\Notification as AppNotification;
use App\Models\User;
use App\Services\Events\EventPushWindow;
use Illuminate\Support\Facades\Queue;

function kyivTime(string $time, string $date = '2027-01-10'): Illuminate\Support\Carbon
{
    return Illuminate\Support\Carbon::parse("{$date} {$time}", config('app.timezone'));
}

function notifyMember(User $user, NotificationsPushType $type): void
{
    AppNotification::query()->create([
        'user_id' => $user->id,
        'title' => 'Тест',
        'body' => 'Тест',
        'type' => $type,
        'data' => ['event_id' => 1],
    ]);
}

test('the delivery time stays inside 08:00–22:00', function (string $at, string $expected) {
    expect(EventPushWindow::deliveryTime(kyivTime($at))->format('Y-m-d H:i'))->toBe($expected);
})->with([
    ['10:00', '2027-01-10 10:00'],
    ['21:59', '2027-01-10 21:59'],
    ['22:00', '2027-01-11 08:00'],
    ['23:30', '2027-01-11 08:00'],
    ['03:00', '2027-01-10 08:00'],
    ['07:59', '2027-01-10 08:00'],
    ['08:00', '2027-01-10 08:00'],
]);

test('an event push created at night is delayed to 08:00, the notification row exists at once', function () {
    Queue::fake();
    $this->travelTo(kyivTime('23:00'));
    $user = User::factory()->create();
    FcmToken::query()->create(['user_id' => $user->id, 'token' => 'tok-1', 'platform' => 'ios', 'active' => true]);

    notifyMember($user, NotificationsPushType::EVENT);

    expect(AppNotification::query()->count())->toBe(1);
    Queue::assertPushed(SendSingleFcmPushJob::class, fn ($job) => $job->delay instanceof DateTimeInterface
        && $job->delay->format('Y-m-d H:i') === '2027-01-11 08:00');
});

test('an event push in the daytime and a fa-fa push at night are not delayed', function () {
    Queue::fake();
    $user = User::factory()->create();
    FcmToken::query()->create(['user_id' => $user->id, 'token' => 'tok-1', 'platform' => 'ios', 'active' => true]);

    $this->travelTo(kyivTime('12:00'));
    notifyMember($user, NotificationsPushType::EVENT);

    $this->travelTo(kyivTime('23:00'));
    notifyMember($user, NotificationsPushType::FA_FA);

    Queue::assertPushed(SendSingleFcmPushJob::class, 2);
    Queue::assertNotPushed(SendSingleFcmPushJob::class, fn ($job) => $job->delay !== null);
});

test('a member whose only push token is inactive gets no phone push', function () {
    Queue::fake();
    $this->travelTo(kyivTime('12:00'));
    $user = User::factory()->create();
    FcmToken::query()->create(['user_id' => $user->id, 'token' => 'tok-off', 'platform' => 'ios', 'active' => false]);

    notifyMember($user, NotificationsPushType::EVENT);

    Queue::assertNotPushed(SendSingleFcmPushJob::class);
});

test('a delayed push whose token was removed in the meantime is dropped quietly', function () {
    $defaults = (new ReflectionClass(SendSingleFcmPushJob::class))->getDefaultProperties();

    expect($defaults['deleteWhenMissingModels'] ?? false)->toBeTrue();
});

// --- A push delayed to the morning is re-checked when it runs ---

function delayedEventJob(FcmToken $token, int $eventId, int $userId): SendSingleFcmPushJob
{
    return new SendSingleFcmPushJob($token, 'Тест', 'Тест', NotificationsPushType::EVENT, ['event_id' => $eventId, 'kind' => 'reminder_hour'], $userId);
}

test('a delayed event push is sent when the token, the owner and the meeting are unchanged', function () {
    $user = User::factory()->create();
    $token = FcmToken::query()->create(['user_id' => $user->id, 'token' => 'tok-ok', 'platform' => 'ios', 'active' => true]);
    $meeting = clubMeeting();
    $messaging = Mockery::mock();
    $messaging->shouldReceive('send')->once();
    app()->instance('firebase.messaging', $messaging);

    delayedEventJob($token, $meeting->id, $user->id)->handle();
});

test('a delayed event push is dropped when pushes were turned off, the device changed hands or the meeting is gone', function (string $case) {
    $user = User::factory()->create();
    $token = FcmToken::query()->create(['user_id' => $user->id, 'token' => 'tok-x', 'platform' => 'ios', 'active' => true]);
    $meeting = clubMeeting();

    match ($case) {
        'pushes off' => $token->update(['active' => false]),
        'other account' => $token->update(['user_id' => User::factory()->create()->id]),
        'meeting inactive' => $meeting->update(['active' => false]),
        'meeting deleted' => $meeting->delete(),
    };

    $messaging = Mockery::mock();
    $messaging->shouldNotReceive('send');
    app()->instance('firebase.messaging', $messaging);

    delayedEventJob($token->fresh(), $meeting->id, $user->id)->handle();
})->with(['pushes off', 'other account', 'meeting inactive', 'meeting deleted']);
