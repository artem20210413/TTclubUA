<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Deletes app sessions (Sanctum tokens) unused for sanctum.inactivity_days days.
 * Such tokens are already rejected by the guard (AppServiceProvider); this only keeps the table clean.
 */
class PruneInactiveTokens extends Command
{
    protected $signature = 'tokens:prune-inactive';

    protected $description = 'Delete Sanctum tokens unused for sanctum.inactivity_days days';

    public function handle(): int
    {
        $days = (int) config('sanctum.inactivity_days');

        if ($days <= 0) {
            $this->info('sanctum.inactivity_days is 0: tokens do not expire, nothing to prune.');

            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days);

        $deleted = PersonalAccessToken::query()
            ->where(fn ($query) => $query
                ->where('last_used_at', '<', $cutoff)
                ->orWhere(fn ($query) => $query->whereNull('last_used_at')->where('created_at', '<', $cutoff)))
            ->delete();

        $this->info("Deleted {$deleted} token(s) unused for {$days}+ days.");

        return self::SUCCESS;
    }
}
