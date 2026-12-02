<?php

namespace App\Console\Commands;

use App\Services\Analytics\Sessions;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Insights: builds visits (analytics_sessions) from events recorded before visits existed, in
 * batches (run by the scheduler each minute until it's done; safe to stop and run again). Visits
 * that start after the update build themselves as their events arrive.
 */
class InsightsBackfill extends Command
{
    protected $signature = 'orderorbit:insights-backfill {--seconds=45}';

    protected $description = 'Build Insights visits from analytics events recorded before them';

    public function handle(): int
    {
        $row = DB::table('platform_settings')->where('key', 'insights_backfill')->first();
        $state = $row ? (json_decode((string) $row->value, true) ?: []) : [];
        if (! $row || ! empty($state['finished'])) {
            return self::SUCCESS;
        }
        // The visits that started by the update are rebuilt from scratch (version 2: grouped).
        if (($state['v'] ?? 1) < 2) {
            $until = (int) ($state['until'] ?? 0);
            $at = DB::table('analytics_events')->where('id', $until)->value('occurred_at') ?? $row->created_at ?? now();
            $state = ['v' => 2, 'cutoff' => Carbon::parse($at)->toIso8601String(), 'cursor' => null];
            DB::table('analytics_sessions')->where('started_at', '<=', Carbon::parse($state['cutoff']))->delete();
            $this->save($state);
        }
        $cutoff = Carbon::parse($state['cutoff']);
        $stop = microtime(true) + max(5, (int) $this->option('seconds'));
        $cursor = $state['cursor'] ?? null;
        do {
            $cursor = Sessions::backfill($cutoff, $cursor);
            $this->save(['cursor' => $cursor] + $state);
        } while ($cursor !== null && microtime(true) < $stop);

        if ($cursor === null) {
            Sessions::markNew();
            $this->save(['finished' => now()->toIso8601String()] + $state);
            $this->info('Insights visits built from older events.');
        }

        return self::SUCCESS;
    }

    private function save(array $state): void
    {
        DB::table('platform_settings')->where('key', 'insights_backfill')->update(['value' => json_encode($state), 'updated_at' => now()]);
    }
}
