<?php

namespace App\Services\Gemini;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class GeminiService
{
    /** dd(GeminiService::generate(Prompt::buildBirthdayPrompt(User::find(1)))->getText()); */
    public static function generate(string $prompt, ?string $model = null): GeminiRequestDto
    {
        $model ??= config('services.gemini.model');

        Log::info("Gemini AI: Sending request to {$model}", [
            'prompt_preview' => mb_substr($prompt, 0, 500).'...', // щоб не забивати лог гігантським текстом
            //            'prompt_preview' => $prompt // щоб не забивати лог гігантським текстом
        ]);

        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent";
        $startTime = microtime(true);
        $response = Http::withHeaders([
            'x-goog-api-key' => config('services.gemini.key'),
        ])->timeout(420)
            // Також можна додати connectTimeout, щоб швидше розуміти, чи живий сервер
            ->connectTimeout(10)
            ->post($url, [
                'contents' => [
                    [
                        'parts' => [
                            ['text' => $prompt],
                        ],
                    ],
                ],
            ]);

        $duration = round(microtime(true) - $startTime, 2);

        if (! $response->ok()) {
            throw new \Exception('Gemini API error: '.$response->body());
        }

        $dto = new GeminiRequestDto($response->json());
        Log::info('Gemini AI: Response received', [
            'served_by' => $response->json('modelVersion'),
            'duration' => $duration.'s',
            'response_preview' => $dto->getText(),
        ]);

        return $dto;
    }

    /**
     * Ask for a JSON answer matching $schema. Throws on an HTTP error, an unfinished answer or broken JSON.
     *
     * @param  string|null  $thinking  Gemini thinkingLevel (minimal|low|medium|high); empty = model default.
     */
    public static function generateJson(
        string $model,
        string $instructions,
        string $input,
        array $schema,
        ?string $thinking = null,
        int $timeout = 80,
    ): array {
        $config = ['responseMimeType' => 'application/json', 'responseSchema' => $schema];

        if (filled($thinking)) {
            $config['thinkingConfig'] = ['thinkingLevel' => $thinking];
        }

        $startTime = microtime(true);

        $response = Http::withHeaders(['x-goog-api-key' => config('services.gemini.key')])
            ->timeout($timeout)
            ->connectTimeout(10)
            ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                'systemInstruction' => ['parts' => [['text' => $instructions]]],
                'contents' => [['parts' => [['text' => $input]]]],
                'generationConfig' => $config,
            ]);

        if (! $response->ok()) {
            throw new \RuntimeException("Gemini API error {$response->status()}: ".$response->body());
        }

        $dto = new GeminiRequestDto($response->json());

        // Google silently reroutes retired models, so log which one really answered.
        Log::info('Gemini AI: JSON response received', [
            'model' => $model,
            'served_by' => $response->json('modelVersion'),
            'duration' => round(microtime(true) - $startTime, 2).'s',
            'finish_reason' => $dto->getFinishReason(),
            'usage' => $response->json('usageMetadata'),
        ]);

        if ($dto->getFinishReason() !== 'STOP') {
            throw new \RuntimeException('Gemini answer is unfinished: '.($dto->getFinishReason() ?? 'no candidates'));
        }

        return json_decode($dto->getText(), true, flags: JSON_THROW_ON_ERROR);
    }
}
