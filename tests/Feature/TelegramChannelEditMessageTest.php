<?php

use App\Notifications\AdHocMessageNotification;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use Illuminate\Support\Facades\Notification;
use Telegram\Bot\Api;
use Telegram\Bot\Objects\Message;

beforeEach(function () {
    config(['telegram.chats.system_errors' => 'errors-chat']);

    $this->telegramApi = Mockery::mock(Api::class);
    app()->instance(Api::class, $this->telegramApi);
});

function sendEditProbe(TelegramMessagePayload $payload): void
{
    Notification::sendNow(TelegramRecipients::routes(['chat-1']), new AdHocMessageNotification($payload));
}

it('edits the given message instead of sending a new one, dropping the buttons by default', function () {
    $this->telegramApi->shouldNotReceive('sendMessage');
    $this->telegramApi->shouldReceive('editMessageText')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'chat-1'
            && $params['message_id'] === 42
            && $params['text'] === 'updated'
            && $params['parse_mode'] === 'HTML'
            && ! array_key_exists('reply_markup', $params))
        ->andReturn(new Message([]));

    sendEditProbe(new TelegramMessagePayload(text: 'updated', editMessageId: 42));
});

it('keeps the given keyboard when editing', function () {
    $keyboard = ['inline_keyboard' => [[['text' => 'OK', 'callback_data' => 'x']]]];
    $this->telegramApi->shouldReceive('editMessageText')
        ->once()
        ->withArgs(fn (array $params) => json_decode($params['reply_markup'], true) === $keyboard)
        ->andReturn(new Message([]));

    sendEditProbe(new TelegramMessagePayload(text: 'updated', replyMarkup: $keyboard, editMessageId: 42));
});

it('logs, alerts and swallows an edit error', function () {
    $this->telegramApi->shouldReceive('editMessageText')->once()->andThrow(new RuntimeException('message to edit not found'));
    $this->telegramApi->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat'
            && str_contains($params['text'], 'message to edit not found'))
        ->andReturn(new Message([]));

    sendEditProbe(new TelegramMessagePayload(text: 'updated', editMessageId: 42));
});

it('returns the telegram response of a normal send', function () {
    $this->telegramApi->shouldReceive('sendMessage')->once()->andReturn(new Message(['message_id' => 5]));

    $response = app(TelegramChannel::class)->send(
        Notification::route('telegram', 'chat-1'),
        new AdHocMessageNotification(new TelegramMessagePayload(text: 'hi')),
    );

    expect($response->message_id)->toBe(5);
});
