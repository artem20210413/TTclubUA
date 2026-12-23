<?php

use App\Services\Digest\GeminiDigestSummarizer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(Tests\TestCase::class);

const DIGEST_MESSAGES = [
    11 => ['line' => '#11 @ivan: Продам диски', 'link' => 'https://t.me/c/123/11'],
    12 => ['line' => '#12 Олег: Беру', 'link' => 'https://t.me/c/123/12'],
];

beforeEach(function () {
    Sleep::fake();
    config()->set('services.gemini.digest', [
        'primary' => ['model' => 'main-model', 'thinking' => 'low'],
        'fallback' => ['model' => 'spare-model', 'thinking' => null],
    ]);
});

function geminiAnswer(array $items, string $finish = 'STOP'): array
{
    // Split in two parts: a long answer may arrive like that.
    [$a, $b] = mb_str_split($json = json_encode(['items' => $items]), (int) ceil(mb_strlen($json) / 2));

    return ['candidates' => [[
        'finishReason' => $finish,
        'content' => ['parts' => [['text' => 'думки', 'thought' => true], ['text' => $a], ['text' => $b]]],
    ]]];
}

it('renders items with an icon and a link to the real message', function () {
    Http::fake(['*' => Http::response(geminiAnswer([
        ['category' => 'market', 'text' => '@ivan продає <диски>', 'message_id' => 11],
        ['category' => 'talk', 'text' => 'Вигадане посилання', 'message_id' => 999],
    ]))]);

    expect((new GeminiDigestSummarizer)->summarize(DIGEST_MESSAGES))->toBe(
        '🏎 @ivan продає &lt;диски&gt; <a href="https://t.me/c/123/11">детальніше</a>'."\n\n".'💬 Вигадане посилання',
    );
});

it('drops links and mentions that the model was talked into and caps the length', function () {
    Http::fake(['*' => Http::response(geminiAnswer([
        ['category' => 'news', 'text' => 'Пишіть @scammer і @iva https://evil.test/x t.me/evil', 'message_id' => 0],
        ['category' => 'news', 'text' => str_repeat('а', 900), 'message_id' => 0],
    ]))]);

    [$first, $second] = explode("\n\n", (new GeminiDigestSummarizer)->summarize(DIGEST_MESSAGES));

    expect($first)->toBe('📰 Пишіть scammer і iva')
        ->and(mb_strlen($second))->toBeLessThan(310);
});

it('tries the main model twice, then the fallback', function () {
    Http::fake([
        '*main-model*' => Http::sequence()->push('overloaded', 503)->push(geminiAnswer([], 'MAX_TOKENS')),
        '*spare-model*' => Http::response(geminiAnswer([['category' => 'tech', 'text' => 'Ок', 'message_id' => 12]])),
    ]);

    expect((new GeminiDigestSummarizer)->summarize(DIGEST_MESSAGES))->toStartWith('🔧 Ок');

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'main-model')
        && $r['generationConfig']['thinkingConfig'] === ['thinkingLevel' => 'low']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'spare-model')
        && ! isset($r['generationConfig']['thinkingConfig']));
});

it('throws when every model fails so the job can retry', function () {
    Http::fake(['*' => Http::response('overloaded', 503)]);

    (new GeminiDigestSummarizer)->summarize(DIGEST_MESSAGES);
})->throws(RuntimeException::class, 'Gemini API error 503');

it('returns empty string without calling AI when there are no messages', function () {
    Http::fake();

    expect((new GeminiDigestSummarizer)->summarize([]))->toBe('');
    Http::assertNothingSent();
});
