<?php

namespace App\Support;

use MaxMind\Db\Reader;
use Throwable;

/**
 * A visitor's country from their IP, read on our own server from DB-IP's free country database
 * (IP Geolocation by DB-IP, https://db-ip.com, CC BY 4.0), so IPs are never sent to another
 * service. The file is downloaded by orderorbit:geoip-update; without it, the country is unknown.
 */
class GeoIp
{
    private static ?Reader $reader = null;

    private static bool $missing = false;

    public static function path(): string
    {
        return storage_path('app/geoip/country.mmdb');
    }

    /** ISO country code ("US"), or null when unknown, private or the database isn't there. */
    public static function country(?string $ip): ?string
    {
        if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }
        try {
            if (! self::$reader && ! self::$missing) {
                is_file(self::path()) ? self::$reader = new Reader(self::path()) : self::$missing = true;
            }
            $code = self::$reader?->get($ip)['country']['iso_code'] ?? null;

            return is_string($code) && strlen($code) === 2 ? strtoupper($code) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Forgets the open file (after an update). */
    public static function reset(): void
    {
        self::$reader = null;
        self::$missing = false;
    }
}
