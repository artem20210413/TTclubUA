<?php

use App\Jobs\SandRegistrationToTg;
use App\Models\Registration;
use Illuminate\Support\Facades\Queue;

test('the application form answers at once and sends the application to Telegram from the queue', function () {
    Queue::fake();

    $this->post(route('web.register.apply'), [
        'name' => 'Іван Петренко',
        'phone' => '380501112233',
        'city_id' => null,
        'no_tt_friend' => 1,
    ])->assertRedirect(route('web.thank-you'));

    $registration = Registration::query()->sole();
    Queue::assertPushed(
        SandRegistrationToTg::class,
        fn (SandRegistrationToTg $job) => $job->registration->is($registration),
    );
});
