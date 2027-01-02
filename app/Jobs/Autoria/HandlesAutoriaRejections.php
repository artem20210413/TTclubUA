<?php

namespace App\Jobs\Autoria;

use App\Enum\EnumAutoriaRejection;
use App\Enum\EnumTelegramEvents;
use App\Notifications\AutoriaAccessDeniedNotification;
use App\Notifications\Support\TelegramRecipients;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Shared AUTO.RIA requests and handling of their rejections for the Autoria sync jobs
 * (specs/009-autoria-package-alert).
 * 403 = the developer package is exhausted or the API key is rejected; 429 = the hourly limit.
 */
trait HandlesAutoriaRejections
{
    /**
     * The API key travels in the query string, and cURL puts the whole URL into the text of a
     * network error, so the key is masked before that text reaches the log and failed_jobs.
     */
    protected function getFromAutoria(string $endpoint, array $query): Response
    {
        try {
            return Http::get("https://developers.ria.com/auto/{$endpoint}", array_merge([
                'api_key' => config('services.autoria.api_key'),
            ], $query));
        } catch (ConnectionException|TransferException $e) {
            // No previous: the nested Guzzle exception has the same URL, and the log prints it too.
            throw new ConnectionException($this->maskApiKey($e->getMessage()));
        }
    }

    protected function maskApiKey(string $text): string
    {
        return str_replace((string) config('services.autoria.api_key'), '***', $text);
    }

    /**
     * Keeps AUTO.RIA's own error text in the log, so the exact reason is known (FR-007).
     */
    protected function logRejection(Response $response, string $request, string $level = 'warning'): void
    {
        Log::log($level, "AUTO.RIA відхилив запит ({$request}): HTTP {$response->status()}", [
            'body' => Str::limit($this->maskApiKey($response->body()), 1000),
        ]);
    }

    /**
     * A 403 cannot succeed until someone renews the package or replaces the key, so the job fails
     * right away without retries (FR-001, FR-002) and the system-errors chat is alerted (FR-003).
     */
    protected function failAccessDenied(Response $response, string $request): void
    {
        $this->logRejection($response, $request, 'error');
        $this->alertAccessDenied(EnumAutoriaRejection::fromResponse($response));
        $this->fail(new RuntimeException("AUTO.RIA відхилив запит ({$request}): HTTP 403"));
    }

    /**
     * At most one alert per reason and calendar day (FR-005): a key disabled on the day the package
     * ran out needs another action, so it is not silenced. Cache::add is atomic, so when many jobs
     * get 403 at once only one of them sends; a delivery failure never reaches the job (FR-009).
     */
    private function alertAccessDenied(EnumAutoriaRejection $reason): void
    {
        if (! Cache::add("autoria:access-denied-alert:{$reason->value}:".now()->toDateString(), true, now()->addDay())) {
            return;
        }

        try {
            Notification::send(
                TelegramRecipients::routes(EnumTelegramEvents::SYSTEM_ERRORS->getIds()),
                new AutoriaAccessDeniedNotification($reason),
            );
        } catch (\Throwable $e) {
            Log::error('Не вдалося сповістити про відмову AUTO.RIA: '.$e->getMessage());
        }
    }
}
