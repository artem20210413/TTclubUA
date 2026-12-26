<?php

use App\Services\Telegram\TokenSafeHttpClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Telegram\Bot\Api;
use Telegram\Bot\Exceptions\TelegramResponseException;
use Telegram\Bot\Exceptions\TelegramSDKException;

const FAKE_BOT_TOKEN = '123456789:AAfake_token-for-tests';

function apiAnswering(mixed $answer): Api
{
    $client = new Client(['handler' => HandlerStack::create(new MockHandler([$answer]))]);

    return new Api(FAKE_BOT_TOKEN, httpClientHandler: new TokenSafeHttpClient($client));
}

test('a network error does not contain the bot token', function () {
    $url = 'https://api.telegram.org/bot'.FAKE_BOT_TOKEN.'/sendMessage';
    $api = apiAnswering(new ConnectException("cURL error 28: timed out for {$url}", new Request('POST', $url)));

    try {
        $api->sendMessage(['chat_id' => 1, 'text' => 'hi']);
        $this->fail('Очікували виняток');
    } catch (TelegramSDKException $e) {
        expect($e->getMessage())->toContain('cURL error 28')->toContain('/bot***/sendMessage')
            ->and((string) $e)->not->toContain(FAKE_BOT_TOKEN);
    }
});

test('Telegram answers and API errors work as before', function () {
    expect(apiAnswering(new Response(200, [], '{"ok":true,"result":214}'))->getChatMemberCount(['chat_id' => 1]))->toBe(214);

    apiAnswering(new Response(403, [], '{"ok":false,"error_code":403,"description":"Forbidden: bot was blocked by the user"}'))
        ->sendMessage(['chat_id' => 1, 'text' => 'hi']);
})->throws(TelegramResponseException::class, 'bot was blocked by the user');

test('the app uses the token-safe client', function () {
    expect(app(Api::class)->getClient()->getHttpClientHandler())->toBeInstanceOf(TokenSafeHttpClient::class);
});
