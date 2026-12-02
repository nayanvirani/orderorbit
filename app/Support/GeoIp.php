<?php

namespace App\Support;

use MaxMind\Db\Reader;
use Throwable;

/**
 * A visitor's country, region and city from their IP, read on our own server from DB-IP's free
 * databases (IP Geolocation by DB-IP, https://db-ip.com, CC BY 4.0), so IPs are never sent to
 * another service. orderorbit:geoip-update downloads the city database (with country) and, as a
 * fallback, the country one; without either, the location is unknown.
 */
class GeoIp
{
    /** @var array<string, Reader|false> */
    private static array $readers = [];

    private static ?array $countries = null;

    /** EU and EEA countries, the UK and Switzerland: where analytics cookies need consent first. */
    public const CONSENT_REGION = ['AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT',
        'RO', 'SK', 'SI', 'ES', 'SE', 'IS', 'LI', 'NO', 'GB', 'CH'];

    public static function path(string $kind = 'country'): string
    {
        return storage_path("app/geoip/{$kind}.mmdb");
    }

    /** Whether any location database is there yet. */
    public static function ready(): bool
    {
        return is_file(self::path('city')) || is_file(self::path('country'));
    }

    /** ['country' => 'IN', 'region' => 'Gujarat', 'city' => 'Ahmedabad'] (each null when unknown). */
    public static function locate(?string $ip): array
    {
        $none = ['country' => null, 'region' => null, 'city' => null];
        if (! $ip || ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return $none;
        }
        foreach (['city', 'country'] as $kind) {
            try {
                if (! ($reader = self::reader($kind))) {
                    continue;
                }
                $r = $reader->get($ip);
                $code = $r['country']['iso_code'] ?? null;
                if (! is_string($code) || strlen($code) !== 2) {
                    return $none;
                }

                return ['country' => strtoupper($code), 'region' => self::name($r['subdivisions'][0]['names'] ?? null), 'city' => self::name($r['city']['names'] ?? null)];
            } catch (Throwable) {
                continue;
            }
        }

        return $none;
    }

    /** ISO country code ("US"), or null when unknown, private or the database isn't there. */
    public static function country(?string $ip): ?string
    {
        return self::locate($ip)['country'];
    }

    /** "India" for "IN" (the code itself when unknown). */
    public static function countryName(?string $code): string
    {
        self::$countries ??= require resource_path('geo/countries.php');

        return $code ? (self::$countries[strtoupper($code)] ?? strtoupper($code)) : 'Unknown';
    }

    /** The country's flag as an emoji ("IN" → 🇮🇳). */
    public static function flag(?string $code): string
    {
        if (! $code || ! preg_match('/^[A-Z]{2}$/', strtoupper($code))) {
            return '🏳️';
        }

        return implode('', array_map(fn ($c) => mb_chr(0x1F1E6 + ord($c) - 65), str_split(strtoupper($code))));
    }

    /** Forgets the open files (after an update). */
    public static function reset(): void
    {
        self::$readers = [];
    }

    private static function reader(string $kind): ?Reader
    {
        if (! array_key_exists($kind, self::$readers)) {
            self::$readers[$kind] = is_file(self::path($kind)) ? new Reader(self::path($kind)) : false;
        }

        return self::$readers[$kind] ?: null;
    }

    private static function name(mixed $names): ?string
    {
        $n = is_array($names) ? ($names['en'] ?? reset($names)) : null;

        return is_string($n) && $n !== '' ? mb_substr($n, 0, 80) : null;
    }
}
