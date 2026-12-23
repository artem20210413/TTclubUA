<?php

namespace App\Services\Digest\Contracts;

interface DigestSummarizer
{
    /**
     * @param  array<int, array{line: string, link: string|null}>  $messages  From DailyDigestCollector, keyed by message id.
     * @return string Telegram HTML; empty when there is nothing worth telling.
     *
     * @throws \Throwable When no model gave a usable answer (the job then retries).
     */
    public function summarize(array $messages): string;
}
