<?php

namespace App\Services\Gemini;

class GeminiRequestDto
{
    public function __construct(public readonly array $json) {}

    public function getFinishReason(): ?string
    {
        return $this->json['candidates'][0]['finishReason'] ?? null;
    }

    public function getText(): string
    {
        // A long answer may come in several parts; "thought" parts are not the answer.
        return collect($this->json['candidates'][0]['content']['parts'] ?? [])
            ->reject(fn (array $part): bool => $part['thought'] ?? false)
            ->pluck('text')
            ->implode('');
    }
}
