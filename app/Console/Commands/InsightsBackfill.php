<?php

namespace App\Console\Commands;

use App\Services\Analytics\Sessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Insights: builds visits (analytics_sessions) from the events recorded before visits existed, a
 * batch at a time (run by the scheduler until it's done). Events after the migration build their
 * own visits as they arrive, so they're left out.
 */
class InsightsBackfill extends Command
{
    protected $signature = 'orderorbit:insights-backfill {--batch=20000}';

    protected $description = 'Build Insights visits from analytics events recorded before them';

    public function handle(): int
    {
        $row = DB::table('platform_settings')->where('key', 'insights_backfill')->first();
        $state = $row ? (json_decode((string) $row->value, true) ?: []) : [];
        $until = (int) ($state['until'] ?? 0);
        $done = (int) ($state['done'] ?? 0);
        if (! $row || $done >= $until) {
            return self::SUCCESS;
        }
        $to = min($until, $done + max(1000, (int) $this->option('batch')));
        Sessions::rebuild(null, $done, $to);
        DB::table('platform_settings')->where('key', 'insights_backfill')->update(['value' => json_encode(['until' => $until, 'done' => $to]), 'updated_at' => now()]);
        $this->info("Insights visits built from events {$done}–{$to} of {$until}.");

        return self::SUCCESS;
    }
}
