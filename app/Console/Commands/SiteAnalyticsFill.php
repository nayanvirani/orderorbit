<?php

namespace App\Console\Commands;

use App\Services\Website\SiteAnalytics;
use App\Support\GeoIp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fills in what older website visits are missing: the channel (from their source and medium) and
 * country, region and city (from the IP, kept 90 days), once the location database is there. Hourly.
 */
class SiteAnalyticsFill extends Command
{
    protected $signature = 'orderorbit:site-analytics-fill';

    protected $description = 'Fill in channel and location for older website visits';

    public function handle(): int
    {
        $channels = 0;
        DB::table('site_hits')->whereNull('channel')->where('kind', 'view')->orderBy('id')->limit(20000)->get(['id', 'source', 'medium', 'referrer'])
            ->each(function ($h) use (&$channels) {
                $host = $h->referrer ? strtolower((string) parse_url($h->referrer, PHP_URL_HOST)) : null;
                DB::table('site_hits')->where('id', $h->id)->update(['channel' => SiteAnalytics::channel($h->source, $h->medium, $host ?: null)]);
                $channels++;
            });

        $places = 0;
        if (GeoIp::ready()) {
            $seen = [];
            DB::table('site_hits')->whereNotNull('ip')->whereNull('city')->whereNull('region')->orderByDesc('id')->limit(20000)->get(['id', 'ip', 'site_visitor_id'])
                ->each(function ($h) use (&$places, &$seen) {
                    $where = $seen[$h->ip] ??= GeoIp::locate($h->ip);
                    if (! $where['country']) {
                        return;
                    }
                    DB::table('site_hits')->where('id', $h->id)->update($where);
                    DB::table('site_visitors')->where('id', $h->site_visitor_id)->whereNull('city')->update($where);
                    $places++;
                });
        }
        if ($channels || $places) {
            $this->info("Filled the channel of {$channels} and the location of {$places} older page views.");
        }

        return self::SUCCESS;
    }
}
