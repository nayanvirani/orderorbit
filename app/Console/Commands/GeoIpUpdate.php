<?php

namespace App\Console\Commands;

use App\Support\GeoIp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Downloads DB-IP's free country database (updated monthly) for the website analytics' countries. */
class GeoIpUpdate extends Command
{
    protected $signature = 'orderorbit:geoip-update {--if-missing : Only when there is no database yet}';

    protected $description = 'Download the IP-to-country database (DB-IP Lite)';

    public function handle(): int
    {
        $path = GeoIp::path();
        if ($this->option('if-missing') && is_file($path)) {
            return self::SUCCESS;
        }
        @mkdir(dirname($path), 0775, true);
        // This month's file, or last month's early in the month.
        foreach ([now(), now()->subMonthNoOverflow()] as $month) {
            $url = 'https://download.db-ip.com/free/dbip-country-lite-'.$month->format('Y-m').'.mmdb.gz';
            try {
                $response = Http::timeout(120)->withOptions(['sink' => $path.'.gz'])->get($url);
                if (! $response->successful()) {
                    continue;
                }
                $data = gzdecode((string) file_get_contents($path.'.gz'));
                @unlink($path.'.gz');
                if ($data === false || strlen($data) < 100000) {
                    continue;
                }
                file_put_contents($path.'.tmp', $data);
                rename($path.'.tmp', $path);
                GeoIp::reset();
                $this->info('Country database updated ('.$month->format('Y-m').', '.round(strlen($data) / 1048576, 1).' MB).');

                return self::SUCCESS;
            } catch (Throwable $e) {
                report($e);
            }
        }
        $this->warn('The country database couldn\'t be downloaded; countries show as unknown until it is.');

        return self::SUCCESS;
    }
}
