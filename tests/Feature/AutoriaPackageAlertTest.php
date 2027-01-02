<?php

use App\Jobs\Autoria\SearchCarsJob;
use App\Jobs\Autoria\SyncCarDetailJob;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Telegram\Bot\Api;

// Real AUTO.RIA answers from the production log.
const AUTORIA_PACKAGE_EXHAUSTED = '{"error":"У Вашому пакеті закінчились запити. Ви не можете робити запити на це API"}';
const AUTORIA_KEY_DISABLED = '{"error":{"code":"API_KEY_DISABLED","message":"The api_key supplied has been disabled. Contact us at https://developers.ria.com/contact/ for assistance"}}';

beforeEach(function () {
    config([
        'telegram.chats.system_errors' => 'errors-chat',
        'services.autoria.api_key' => 'test-key',
    ]);

    $this->telegram = Mockery::mock(Api::class);
    app()->instance(Api::class, $this->telegram);
});

function fakeAutoria(int $status, string $body = '{"error":"test"}'): void
{
    Http::fake(['developers.ria.com/*' => Http::response($body, $status)]);
}

function isAutoriaAlert(array $params, string $text, string $button, string $url): bool
{
    $sentButton = json_decode($params['reply_markup'] ?? '', true)['inline_keyboard'][0][0] ?? [];

    return $params['chat_id'] === 'errors-chat'
        && str_contains($params['text'], 'AUTO.RIA: синхронізацію авто зупинено')
        && str_contains($params['text'], $text)
        && ($sentButton['text'] ?? null) === $button
        && ($sentButton['url'] ?? null) === $url;
}

function runAutoriaJob(SearchCarsJob|SyncCarDetailJob $job): SearchCarsJob|SyncCarDetailJob
{
    $job->withFakeQueueInteractions();
    $job->handle();

    return $job;
}

// US1 — admins are told when the AUTO.RIA package runs out

it('alerts the system-errors chat with a renew button when the package is exhausted', function () {
    fakeAutoria(403, AUTORIA_PACKAGE_EXHAUSTED);
    $this->telegram->shouldReceive('sendMessage')->once()
        ->withArgs(fn (array $params) => isAutoriaAlert($params, 'закінчився пакет запитів', '🔄 Продовжити пакет', 'https://developers.ria.com/payment/')
            && ! str_contains($params['text'], 'AUTORIA_API_KEY'))
        ->andReturn([]);

    runAutoriaJob(new SearchCarsJob);
});

it('asks to replace the key, not to renew the package, when AUTO.RIA rejects the API key', function (string $body) {
    fakeAutoria(403, $body);
    $this->telegram->shouldReceive('sendMessage')->once()
        ->withArgs(fn (array $params) => isAutoriaAlert($params, 'AUTORIA_API_KEY', '🔑 Відкрити кабінет', 'https://developers.ria.com/account/')
            && ! str_contains($params['text'], 'закінчився пакет'))
        ->andReturn([]);

    runAutoriaJob(new SearchCarsJob);
})->with([
    'disabled' => AUTORIA_KEY_DISABLED,
    'invalid' => '{"error":{"code":"API_KEY_INVALID","message":"An invalid api_key was supplied. Get one at https://developers.ria.com"}}',
    'missing' => '{"error":{"code":"API_KEY_MISSING","message":"No api_key was supplied. Get one at https://developers.ria.com"}}',
]);

it('says the reason is unknown when the 403 answer is not recognized', function (string $body) {
    fakeAutoria(403, $body);
    $this->telegram->shouldReceive('sendMessage')->once()
        ->withArgs(fn (array $params) => isAutoriaAlert($params, 'причину розпізнати не вдалося', '🔎 Відкрити кабінет', 'https://developers.ria.com/account/'))
        ->andReturn([]);

    runAutoriaJob(new SearchCarsJob)->assertFailed();
})->with([
    'other text' => '{"error":"Forbidden"}',
    'other code' => '{"error":{"code":"OVER_LIMIT"}}',
    'other key code' => '{"error":{"code":"API_KEY_UNAUTHORIZED"}}',
    'no code' => '{"error":{"message":"Forbidden"}}',
    'not JSON' => '<html><body>403 Forbidden</body></html>',
    'empty' => '',
]);

it('alerts about the key even if the package alert was sent the same day', function () {
    Http::fakeSequence('developers.ria.com/*')
        ->push(AUTORIA_PACKAGE_EXHAUSTED, 403)
        ->push(AUTORIA_KEY_DISABLED, 403)
        ->push(AUTORIA_KEY_DISABLED, 403);
    $texts = [];
    $this->telegram->shouldReceive('sendMessage')->twice()->andReturnUsing(function (array $params) use (&$texts) {
        $texts[] = $params['text'];

        return [];
    });

    runAutoriaJob(new SearchCarsJob);
    runAutoriaJob(new SearchCarsJob);
    runAutoriaJob(new SearchCarsJob);

    expect($texts[0])->toContain('закінчився пакет запитів')
        ->and($texts[1])->toContain('AUTORIA_API_KEY');
});

it('sends only one alert a day however many jobs get 403', function () {
    fakeAutoria(403, AUTORIA_PACKAGE_EXHAUSTED);
    $this->telegram->shouldReceive('sendMessage')->once()->andReturn([]);

    runAutoriaJob(new SearchCarsJob);
    runAutoriaJob(new SyncCarDetailJob(101));
    runAutoriaJob(new SyncCarDetailJob(102));
});

it('alerts again on the next day while the package is still exhausted', function () {
    fakeAutoria(403, AUTORIA_PACKAGE_EXHAUSTED);
    $this->telegram->shouldReceive('sendMessage')->twice()
        ->withArgs(fn (array $params) => str_contains($params['text'], 'закінчився пакет запитів'))
        ->andReturn([]);

    runAutoriaJob(new SearchCarsJob);
    runAutoriaJob(new SearchCarsJob);

    $this->travel(1)->days();

    runAutoriaJob(new SearchCarsJob);
});

it('does not alert on the hourly limit (429)', function () {
    fakeAutoria(429);
    $this->telegram->shouldNotReceive('sendMessage');

    runAutoriaJob(new SearchCarsJob)->assertReleased();
    runAutoriaJob(new SyncCarDetailJob(101))->assertReleased();
});

it('still fails the job when the alert cannot be delivered', function () {
    fakeAutoria(403);
    $this->telegram->shouldReceive('sendMessage')->once()->andThrow(new RuntimeException('telegram is down'));

    runAutoriaJob(new SearchCarsJob)->assertFailed();
});

// US2 — the sync stops retrying once access is denied

it('fails the search after one attempt on 403 and starts no detail jobs', function () {
    Queue::fake();
    fakeAutoria(403);
    $this->telegram->shouldReceive('sendMessage')->once()->andReturn([]);

    $job = runAutoriaJob(new SearchCarsJob);

    $job->assertFailed();
    $job->assertNotReleased();
    Queue::assertNothingPushed();
});

it('fails the listing-detail job after one attempt on 403', function () {
    fakeAutoria(403);
    $this->telegram->shouldReceive('sendMessage')->once()->andReturn([]);

    $job = runAutoriaJob(new SyncCarDetailJob(101));

    $job->assertFailed();
    $job->assertNotReleased();
});

it('keeps the hourly limit as a release, not a failure', function () {
    fakeAutoria(429);
    $this->telegram->shouldNotReceive('sendMessage');

    $job = runAutoriaJob(new SearchCarsJob);

    $job->assertReleased();
    $job->assertNotFailed();
});

it('keeps throwing on other AUTO.RIA errors so the queue retries them, without alerting', function () {
    fakeAutoria(500);
    $this->telegram->shouldNotReceive('sendMessage');

    expect(fn () => runAutoriaJob(new SearchCarsJob))->toThrow(Exception::class, 'Search API невдало: 500')
        ->and(fn () => runAutoriaJob(new SyncCarDetailJob(101)))->toThrow(Exception::class, 'Detail API failed for ID 101');
});

// US3 — maintainers see AUTO.RIA's exact error text

it('logs the AUTO.RIA response on 403', function () {
    Log::spy();
    fakeAutoria(403, '{"error":{"code":"OVER_LIMIT"}}');
    $this->telegram->shouldReceive('sendMessage')->once()->andReturn([]);

    runAutoriaJob(new SearchCarsJob);

    Log::shouldHaveReceived('log')
        ->withArgs(fn (string $level, string $message, array $context = []) => $level === 'error'
            && str_contains($message, 'пошук, сторінка 0')
            && str_contains($message, 'HTTP 403')
            && ($context['body'] ?? null) === '{"error":{"code":"OVER_LIMIT"}}')
        ->once();
});

it('logs the AUTO.RIA response on 429', function () {
    Log::spy();
    fakeAutoria(429, 'Too Many Requests');
    $this->telegram->shouldNotReceive('sendMessage');

    runAutoriaJob(new SyncCarDetailJob(555));

    Log::shouldHaveReceived('log')
        ->withArgs(fn (string $level, string $message, array $context = []) => $level === 'warning'
            && str_contains($message, 'оголошення 555')
            && str_contains($message, 'HTTP 429')
            && ($context['body'] ?? null) === 'Too Many Requests')
        ->once();
});

it('keeps only an excerpt of a long AUTO.RIA response in the log', function () {
    Log::spy();
    fakeAutoria(429, str_repeat('x', 5000));
    $this->telegram->shouldNotReceive('sendMessage');

    runAutoriaJob(new SearchCarsJob);

    Log::shouldHaveReceived('log')
        ->withArgs(fn (string $level, string $message, array $context = []) => ($context['body'] ?? null) === str_repeat('x', 1000).'...')
        ->once();
});

// The API key is part of the URL, and cURL prints the URL in its errors

it('keeps the API key out of network errors', function (SearchCarsJob|SyncCarDetailJob $job, Closure $failure) {
    Http::fake(['developers.ria.com/*' => $failure('cURL error 28: Connection timed out for https://developers.ria.com/auto/x?api_key=test-key&page=0')]);
    $this->telegram->shouldNotReceive('sendMessage');

    try {
        runAutoriaJob($job);
        $this->fail('Очікували виняток');
    } catch (ConnectionException $e) {
        expect($e->getMessage())->toContain('cURL error 28')->toContain('api_key=***&page=0')
            ->and((string) $e)->not->toContain('test-key');
    }
})->with([
    'search' => fn () => new SearchCarsJob,
    'listing details' => fn () => new SyncCarDetailJob(101),
])->with([
    'connection error' => [fn (string $message) => Http::failedConnection($message)],
    'broken transfer' => [fn (string $message) => fn () => throw new RequestException($message, new Request('GET', 'https://developers.ria.com/auto/x?api_key=test-key&page=0'))],
]);

it('keeps the API key out of logged AUTO.RIA answers', function (int $status) {
    Log::spy();
    fakeAutoria($status, 'Cannot open /auto/info?back=%3Fapi_key%3Dtest-key');
    $this->telegram->shouldReceive('sendMessage')->andReturn([]);

    try {
        runAutoriaJob(new SyncCarDetailJob(101));
    } catch (Exception) {
        // 500 кидає виняток для повтору; тут важливий лише запис у лозі.
    }

    $isMasked = fn (array $context) => ($context['body'] ?? null) === 'Cannot open /auto/info?back=%3Fapi_key%3D***';
    $status === 500
        ? Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => $isMasked($context))->once()
        : Log::shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context = []) => $isMasked($context))->once();
})->with([403, 429, 500]);

it('still sends the API key and the query to AUTO.RIA', function () {
    Http::fake(['developers.ria.com/*' => Http::response('', 404)]);

    runAutoriaJob(new SyncCarDetailJob(101));

    Http::assertSent(fn ($request) => $request->url() === 'https://developers.ria.com/auto/info?api_key=test-key&auto_id=101');
});

it('sends the page and the filters with the search', function () {
    fakeAutoria(429);

    runAutoriaJob(new SearchCarsJob(page: 2));

    Http::assertSent(function ($request) {
        [$url, $query] = explode('?', $request->url());
        parse_str($query, $params);

        return $url === 'https://developers.ria.com/auto/search' && $params == [
            'api_key' => 'test-key',
            'page' => '2',
            'category_id' => '1',
            'countpage' => '100',
            'marka_id' => ['6', '6', '6'],
            'model_id' => ['1837', '33483', '3452'],
        ];
    });
});
