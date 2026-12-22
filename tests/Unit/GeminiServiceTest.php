<?php

use App\Services\Gemini\GeminiService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(Tests\TestCase::class);

it('takes the model from the config unless one is given', function () {
    config()->set('services.gemini.model', 'config-model');
    Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Ок']]]]]])]);

    expect(GeminiService::generate('Привіт')->getText())->toBe('Ок');
    GeminiService::generate('Привіт', 'other-model');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'models/config-model:'));
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'models/other-model:'));
});
