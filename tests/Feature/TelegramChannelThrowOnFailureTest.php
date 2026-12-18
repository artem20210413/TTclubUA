<?php

use App\Models\TelegramMessage;
use App\Notifications\AdHocMessageNotification;
use App\Notifications\Support\TelegramMessagePayload;
use App\Notifications\Support\TelegramRecipients;
use Illuminate\Support\Facades\Notification;
use Telegram\Bot\Api;

beforeEach(function () {
    config(['telegram.chats.system_errors' => 'errors-chat']);

    $this->telegramApi = Mockery::mock(Api::class);
    app()->instance(Api::class, $this->telegramApi);
});

function sendThrowOnFailureProbe(bool $throwOnFailure): void
{
    Notification::sendNow(
        TelegramRecipients::routes(['chat-1']),
        new AdHocMessageNotification(new TelegramMessagePayload(text: 'x', throwOnFailure: $throwOnFailure)),
    );
}

it('rethrows a send error after logging and alerting when the payload opts in', function () {
    $this->telegramApi->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'chat-1')
        ->andThrow(new RuntimeException('boom', 500));
    $this->telegramApi->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat' && str_contains($params['text'], 'boom'))
        ->andReturn([]);

    expect(fn () => sendThrowOnFailureProbe(true))->toThrow(RuntimeException::class, 'boom');

    expect(TelegramMessage::where('chat_id', 'chat-1')->exists())->toBeTrue();
});

it('still swallows a send error when the payload does not opt in', function () {
    $this->telegramApi->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'chat-1')
        ->andThrow(new RuntimeException('boom', 500));
    $this->telegramApi->shouldReceive('sendMessage')
        ->once()
        ->withArgs(fn (array $params) => $params['chat_id'] === 'errors-chat')
        ->andReturn([]);

    sendThrowOnFailureProbe(false);

    expect(TelegramMessage::where('chat_id', 'chat-1')->exists())->toBeTrue();
});
