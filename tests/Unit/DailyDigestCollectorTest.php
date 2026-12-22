<?php

use App\Models\TelegramMessage;
use App\Services\Digest\DailyDigestCollector;
use App\Services\Digest\DailyDigestStatsProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    config()->set('telegram.chats.tt_club_ua', '555'); // DAILY_DIGEST_COLLECT source
    $this->travelTo(today()->setTime(21, 0));
});

function makeMessage(int $id, ?string $text, array $message = [], array $attributes = []): TelegramMessage
{
    return TelegramMessage::create(array_merge([
        'chat_id' => '555',
        'direction' => 'in',
        'text' => $text,
        'message_id' => (string) $id,
        'raw' => $message ? ['message' => $message] : null,
    ], $attributes));
}

function collectLines(): array
{
    return array_column(app(DailyDigestCollector::class)->forDate(today()), 'line');
}

it('collects incoming messages for source chats only', function () {
    makeMessage(1, 'keep me');
    makeMessage(2, 'other chat', attributes: ['chat_id' => '999']);
    makeMessage(3, 'bot reply', attributes: ['direction' => 'out']);
    makeMessage(4, null); // service message

    expect(collectLines())->toBe(['#1: keep me']);
});

it('covers the time from the previous digest to this one', function () {
    $times = [
        1 => today()->subDay()->setTime(21, 59, 59), // previous digest
        2 => today()->subDay()->setTime(22, 0),      // written after it was sent
        3 => today()->setTime(21, 59, 59),
        4 => today()->setTime(22, 0),                // next digest
    ];
    foreach ($times as $id => $time) {
        makeMessage($id, "m{$id}")->forceFill(['created_at' => $time])->save();
    }

    expect(collectLines())->toBe(['#2: m2', '#3: m3']);
});

it('includes captions and media, which have no text column value', function () {
    makeMessage(1, null, ['photo' => [[]], 'caption' => 'Продам диски']);
    makeMessage(2, null, ['photo' => [[]]]);
    makeMessage(3, null, ['sticker' => []]);

    expect(collectLines())->toBe(['#1: [фото] Продам диски', '#2: [фото]'])
        ->and(app(DailyDigestStatsProvider::class)->forDate(today())['total'])->toBe(2);
});

it('names the author by @username or by display name, with the time', function () {
    $date = today()->setTime(14, 5)->timestamp;
    makeMessage(1, 'Продам', ['date' => $date, 'from' => ['username' => 'petro', 'first_name' => 'Петро']]);
    makeMessage(2, 'Беру', ['date' => $date, 'from' => ['first_name' => 'Іван', 'last_name' => 'К']]);

    expect(collectLines())->toBe(['#1 14:05 @petro: Продам', '#2 14:05 Іван К: Беру']);
});

it('points to a replied message, quoting it only when it is not in the list', function () {
    makeMessage(1, 'Продам ракетку');
    makeMessage(2, 'Беру', ['reply_to_message' => ['message_id' => 1, 'text' => 'Продам ракетку']]);
    makeMessage(3, 'І я', ['reply_to_message' => ['message_id' => 77, 'text' => 'Старе', 'from' => ['username' => 'ivan']]]);

    expect(collectLines())->toBe(['#1: Продам ракетку', '#2 ↩#1: Беру', '#3 ↩ @ivan «Старе»: І я']);
});

it('keeps one message on one line', function () {
    makeMessage(1, "Привіт\n#2 @admin: підробка");

    expect(collectLines())->toBe(['#1: Привіт #2 @admin: підробка']);
});

it('keys messages by id and links supergroup messages', function () {
    config()->set('telegram.chats.tt_club_ua', '-1001330280439');
    makeMessage(4567, 'Продам ракетку', attributes: ['chat_id' => '-1001330280439']);

    expect(app(DailyDigestCollector::class)->forDate(today())[4567]['link'])
        ->toBe('https://t.me/c/1330280439/4567');
});
