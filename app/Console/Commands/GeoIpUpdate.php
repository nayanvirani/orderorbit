<?php

namespace App\Console\Commands;

use App\Support\GeoIp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Downloads DB-IP's free city database (country, region and city), or the country one, for the website analytics. */
class GeoIpUpdate extends Command
{
    protected $signature = 'orderorbit:geoip-update {--if-missing : Only when there is no database yet}';

    protected $description = 'Download the IP location databases (DB-IP Lite)';

    public function handle(): int
    {
        @mkdir(dirname(GeoIp::path()), 0775, true);
        $got = false;
        foreach (['city', 'country'] as $kind) {
            if ($this->option('if-missing') && is_file(GeoIp::path($kind))) {
                $got = true;

                continue;
            }
            $got = $this->download($kind) || $got;
            if ($kind === 'city' && is_file(GeoIp::path('city'))) {
                break; // the city database has the country too
            }
        }
        GeoIp::reset();
        if (! $got) {
            $this->warn('No location database could be downloaded; locations show as unknown until one is.');
        }

        return self::SUCCESS;
    }

    private function download(string $kind): bool
    {
        $path = GeoIp::path($kind);
        // This month's file, or last month's early in the month.
        foreach ([now(), now()->subMonthNoOverflow()] as $month) {
            $url = "https://download.db-ip.com/free/dbip-{$kind}-lite-".$month->format('Y-m').'.mmdb.gz';
            try {
                $response = Http::timeout(600)->withOptions(['sink' => $path.'.gz'])->get($url);
                if (! $response->successful()) {
                    continue;
                }
                // Unpacked in pieces: the city file is over 100 MB.
                $in = gzopen($path.'.gz', 'rb');
                $out = fopen($path.'.tmp', 'wb');
                while (! gzeof($in)) {
                    fwrite($out, gzread($in, 1 << 20));
                }
                gzclose($in);
                fclose($out);
                @unlink($path.'.gz');
                if (filesize($path.'.tmp') < 100000) {
                    @unlink($path.'.tmp');

                    continue;
                }
                rename($path.'.tmp', $path);
                $this->info(ucfirst($kind).' database updated ('.$month->format('Y-m').', '.round(filesize($path) / 1048576).' MB).');

                return true;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return false;
    }
}
