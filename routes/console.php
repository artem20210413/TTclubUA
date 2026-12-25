<?php

//
use App\Services\Digest\DigestMessageQuery;
use App\Services\Monobank\MonobankService;
use App\Services\Quiz\CarQuizService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

// app(Schedule::class)->command('autoria_serch:sync')->weeklyOn(1, '01:00');
// app(Schedule::class)->command('autoria_serch:sync')->weeklyOn(4, '01:00');
app(Schedule::class)->command('autoria_serch:sync')->dailyAt('06:00');
app(Schedule::class)->command('autoria_serch:sync')->dailyAt('15:00');

app(Schedule::class)->command('audit:prune --days=365')->dailyAt('02:55');
// app(Schedule::class)->command('clear:mention 30')->dailyAt('03:00');
app(Schedule::class)->command('clear:mention-media 365')->dailyAt('03:00');
app(Schedule::class)->command('clear:registration 30')->dailyAt('03:15');
app(Schedule::class)->command('tokens:prune-inactive')->dailyAt('03:25');
// app(Schedule::class)->command('clear:mono-prune 90')->dailyAt('03:30');
app(Schedule::class)->call(fn () => (new MonobankService)->checkWebhook())->dailyAt('04:00');

app(Schedule::class)->command('tg:send-daily-digest')->dailyAt(DigestMessageQuery::SEND_AT);
app(Schedule::class)->command('clear:telegram-messages 365')->dailyAt('03:20');
app(Schedule::class)->command('tg:unpin-expired-messages')->everyFiveMinutes();

// Якщо команда не спрацює, загадку створить перший запит дня; про невдачу команда пише в чат системних помилок.
app(Schedule::class)->command('quiz:create')->dailyAt(config('quiz.day_starts_at'))->timezone(CarQuizService::TIMEZONE);

app(Schedule::class)->command('tg:sending-list-of-birthdays 0')->dailyAt('09:00');
app(Schedule::class)->command('tg:send-stats-mention')->monthlyOn(1, '10:00');
app(Schedule::class)->command('tg:sending-list-of-birthdays 8')->weeklyOn(0, '15:00');
// app(Schedule::class)->command('tg:sending-list-of-birthdays 8')->everyMinute();

// test
