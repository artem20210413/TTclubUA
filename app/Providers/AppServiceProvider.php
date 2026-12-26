<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Digest\Contracts\DigestSummarizer;
use App\Services\Digest\GeminiDigestSummarizer;
use App\Services\Telegram\TokenSafeHttpClient;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Telegram\Bot\Api;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Api::class, fn () => new Api(config('services.telegram.token')));
        // extend, а не singleton вище: SDK-провайдер реєструє свій Api і перекриває його.
        $this->app->extend(Api::class, fn (Api $api) => $api->setHttpClientHandler(new TokenSafeHttpClient));
        $this->app->bind(DigestSummarizer::class, GeminiDigestSummarizer::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Extra token checks for every auth:sanctum route (a rejected token gives the usual 401):
        // a deactivated member's tokens never work, and a token unused for
        // sanctum.inactivity_days days expires.
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            if (! $isValid) {
                return false;
            }

            if ($token->tokenable instanceof User && ! $token->tokenable->active) {
                return false;
            }

            $days = (int) config('sanctum.inactivity_days');

            return $days <= 0 || ($token->last_used_at ?? $token->created_at)->gt(now()->subDays($days));
        });
    }
}
