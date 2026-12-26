<?php

use App\Models\User;
use App\Services\Telegram\Dto\TelegramWebhookDto;
use App\Services\Telegram\TelegramActionPublicHandler;
use Telegram\Bot\Api;

const COUNT_CLUB_CHAT = -100500;

beforeEach(function () {
    config([
        'telegram.chats.tt_club_ua' => (string) COUNT_CLUB_CHAT,
        'telegram.chats.welcome' => 'log-chat',
    ]);

    $this->sent = [];
    $this->api = Mockery::mock(Api::class);
    $this->api->shouldReceive('sendMessage')->andReturnUsing(function (array $params) {
        $this->sent[$params['chat_id']] = $params['text'];

        return [];
    });
    app()->instance(Api::class, $this->api);
});

function leftUpdate(string $oldStatus, string $newStatus): TelegramWebhookDto
{
    $user = ['id' => 777, 'first_name' => 'Ruslan'];

    return new TelegramWebhookDto(['chat_member' => [
        'chat' => ['id' => COUNT_CLUB_CHAT, 'type' => 'supergroup', 'title' => 'TT club'],
        'from' => $user,
        'old_chat_member' => ['status' => $oldStatus, 'user' => $user],
        'new_chat_member' => ['status' => $newStatus, 'user' => $user],
    ]]);
}

function joinedUpdate(int $members): TelegramWebhookDto
{
    return new TelegramWebhookDto(['message' => [
        'message_id' => 1,
        'chat' => ['id' => COUNT_CLUB_CHAT, 'type' => 'supergroup', 'title' => 'TT club'],
        'from' => ['id' => 1, 'first_name' => 'Lilia'],
        'new_chat_members' => array_map(fn (int $i) => ['id' => 800 + $i, 'first_name' => "New{$i}"], range(1, $members)),
    ]]);
}

test('leave and kick notifications show the member count before and after', function (string $status) {
    $this->api->shouldReceive('getChatMemberCount')->once()->with(['chat_id' => COUNT_CLUB_CHAT])->andReturn(214);

    (new TelegramActionPublicHandler(leftUpdate('member', $status)))->handler();

    expect($this->sent['log-chat'])->toContain('Ruslan')->toEndWith("\n👥 Було 215 → стало 214");
})->with(['left', 'kicked']);

test('join notification counts everyone added at once, the welcome has no count', function () {
    $this->api->shouldReceive('getChatMemberCount')->once()->andReturn(217);

    (new TelegramActionPublicHandler(joinedUpdate(2)))->handler();

    expect($this->sent['log-chat'])->toEndWith("\n👥 Було 215 → стало 217")
        ->and($this->sent[COUNT_CLUB_CHAT])->not->toContain('👥 Було');
});

test('banning someone who has already left shows no count', function () {
    $this->api->shouldNotReceive('getChatMemberCount');

    (new TelegramActionPublicHandler(leftUpdate('left', 'kicked')))->handler();

    expect($this->sent['log-chat'])->toContain('Ruslan')->not->toContain('👥');
});

test('the notification is still sent when Telegram does not return the count', function () {
    $this->api->shouldReceive('getChatMemberCount')->once()->andThrow(new Exception('timeout'));

    (new TelegramActionPublicHandler(leftUpdate('member', 'left')))->handler();

    expect($this->sent['log-chat'])->toContain('Ruslan')->not->toContain('👥');
});

test('the account is deactivated before the notification goes to Telegram', function () {
    $user = User::factory()->create(['telegram_id' => 777, 'active' => true]);
    $activeDuringRequest = null;
    $this->api->shouldReceive('getChatMemberCount')->once()->andReturnUsing(function () use ($user, &$activeDuringRequest) {
        $activeDuringRequest = (bool) $user->fresh()->active;

        return 214;
    });

    (new TelegramActionPublicHandler(leftUpdate('member', 'left')))->handler();

    expect($activeDuringRequest)->toBeFalse()
        ->and($this->sent)->toHaveKey('log-chat');
});
