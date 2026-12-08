<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Seasonal looks for the public website: a festive palette and decorations over the normal design
 * (config/site_seasons.php, styles in public/css/seasons/). Which look a visitor sees comes from the
 * rules set in Internal Admin › Website design: each rule is a look, the countries it's for (none:
 * everyone) and optional dates; the first rule that fits the visitor's country (from their IP, on
 * our own server) and today wins.
 *
 * Preview: ?season=<look> shows a look, ?country=GB shows what visitors from that country see; both
 * are kept for that browser by a cookie until ?season=off.
 */
class SiteSeason
{
    public const FESTIVALS = ['christmas' => 'Christmas', 'kite' => 'Kite Festival (Makar Sankranti)', 'valentines' => "Valentine's Day"];

    public const MAX_RULES = 20;

    private const LOOK_COOKIE = 'oo_site_season';

    private const COUNTRY_COOKIE = 'oo_site_country';

    /** Older links and settings: "christmas" was Silent Night. */
    private const ALIASES = ['christmas' => 'christmas-silent-night'];

    /** @return array<string, array{name: string, festival: string, icon: string, text: string, particles: array}> */
    public static function looks(): array
    {
        return config('site_seasons', []);
    }

    public static function look(?string $key): ?array
    {
        $key = self::ALIASES[$key] ?? $key;

        return $key !== null ? (self::looks()[$key] ?? null) : null;
    }

    /** "Christmas · Classic". */
    public static function label(string $key): string
    {
        $look = self::look($key);

        return $look ? (self::FESTIVALS[$look['festival']] ?? $look['festival']).' · '.$look['name'] : $key;
    }

    /** The look this request shows (its key), or null for the normal design. */
    public static function current(): ?string
    {
        $request = request();
        if (! $request->attributes->has('site_season')) {
            $request->attributes->set('site_season', self::resolve());
        }

        return $request->attributes->get('site_season');
    }

    /** Whether this browser is previewing (a look or a country) rather than seeing what visitors see. */
    public static function previewing(): bool
    {
        self::current();

        return (bool) request()->attributes->get('site_season_preview');
    }

    /** The country being previewed, if any. */
    public static function previewCountry(): ?string
    {
        self::current();

        return request()->attributes->get('site_season_country');
    }

    private static function resolve(): ?string
    {
        $request = request();
        $asked = $request->query('season');
        $askedCountry = strtoupper((string) $request->query('country'));
        // Leaving the preview: back to what this visitor really sees.
        if ($asked === 'off') {
            Cookie::queue(Cookie::forget(self::LOOK_COOKIE));
            Cookie::queue(Cookie::forget(self::COUNTRY_COOKIE));

            return self::forCountry(GeoIp::country($request->ip()));
        }
        $country = null;
        $look = is_string($asked) ? (self::ALIASES[$asked] ?? $asked) : null;
        if (preg_match('/^[A-Z]{2}$/', $askedCountry)) {
            Cookie::queue(self::COUNTRY_COOKIE, $askedCountry, 60 * 24 * 7);
            $country = $askedCountry;
            // A country on its own previews what that country's visitors see.
            if ($look === null) {
                Cookie::queue(Cookie::forget(self::LOOK_COOKIE));
                $request->cookies->remove(self::LOOK_COOKIE);
            }
        } elseif (preg_match('/^[A-Z]{2}$/', (string) $request->cookie(self::COUNTRY_COOKIE))) {
            $country = (string) $request->cookie(self::COUNTRY_COOKIE);
        }
        if ($country) {
            $request->attributes->set('site_season_preview', true);
            $request->attributes->set('site_season_country', $country);
        }

        if ($look !== null && isset(self::looks()[$look])) {
            Cookie::queue(self::LOOK_COOKIE, $look, 60 * 24 * 7);
            $request->attributes->set('site_season_preview', true);

            return $look;
        }
        $kept = (string) $request->cookie(self::LOOK_COOKIE);
        $kept = self::ALIASES[$kept] ?? $kept;
        if ($look === null && isset(self::looks()[$kept])) {
            $request->attributes->set('site_season_preview', true);

            return $kept;
        }

        return self::forCountry($country ?? GeoIp::country($request->ip()));
    }

    /** What visitors from this country (null: unknown) see today. */
    public static function forCountry(?string $country, ?string $today = null): ?string
    {
        $today ??= now()->toDateString();
        foreach (self::rules() as $rule) {
            if (($rule['from'] && $today < $rule['from']) || ($rule['until'] && $today > $rule['until'])) {
                continue;
            }
            if ($rule['countries'] === [] || ($country !== null && in_array($country, $rule['countries'], true))) {
                return $rule['look'];
            }
        }

        return null;
    }

    /**
     * The saved rules, country rules before "everyone" rules.
     *
     * @return list<array{look: string, countries: list<string>, from: ?string, until: ?string}>
     */
    public static function rules(): array
    {
        try {
            $value = Cache::remember('site-season', 300, fn () => (string) DB::table('platform_settings')->where('key', 'site_season')->value('value'));
        } catch (Throwable) {
            return [];
        }
        $saved = json_decode($value ?: 'null', true);
        // Before country rules: one look for everyone ("christmas").
        if (is_string($saved)) {
            $saved = ['rules' => [['look' => $saved, 'countries' => []]]];
        }

        return self::clean(is_array($saved) ? (array) ($saved['rules'] ?? []) : []);
    }

    /**
     * Saves the rules (unknown looks, countries and bad dates are dropped). Returns what was dropped.
     *
     * @return list<string>
     */
    public static function saveRules(array $rules): array
    {
        $dropped = [];
        foreach (array_slice($rules, 0, self::MAX_RULES) as $i => $rule) {
            $n = $i + 1;
            if (! is_array($rule) || ! self::look($rule['look'] ?? null)) {
                if (is_array($rule) && ! empty($rule['look'])) {
                    $dropped[] = "rule {$n} (unknown look)";
                }

                continue;
            }
            foreach (self::countryCodes($rule['countries'] ?? []) as $code) {
                if (! self::validCountry($code)) {
                    $dropped[] = "rule {$n}: country {$code}";
                }
            }
            foreach (['from', 'until'] as $k) {
                if (! empty($rule[$k]) && ! self::date($rule[$k])) {
                    $dropped[] = "rule {$n}: {$k} date";
                }
            }
        }
        $clean = self::clean($rules);
        DB::table('platform_settings')->updateOrInsert(['key' => 'site_season'], ['value' => json_encode(['rules' => $clean]), 'updated_at' => now(), 'created_at' => now()]);
        Cache::forget('site-season');

        return $dropped;
    }

    /** Switches every look off. */
    public static function off(): void
    {
        self::saveRules([]);
    }

    /** @return list<array{look: string, countries: list<string>, from: ?string, until: ?string}> */
    private static function clean(array $rules): array
    {
        $out = [];
        foreach (array_slice($rules, 0, self::MAX_RULES) as $rule) {
            $look = is_array($rule) ? (self::ALIASES[$rule['look'] ?? ''] ?? ($rule['look'] ?? null)) : null;
            if (! is_string($look) || ! isset(self::looks()[$look])) {
                continue;
            }
            $from = self::date($rule['from'] ?? null);
            $until = self::date($rule['until'] ?? null);
            $out[] = [
                'look' => $look,
                'countries' => array_values(array_unique(array_filter(self::countryCodes($rule['countries'] ?? []), [self::class, 'validCountry']))),
                'from' => $from,
                'until' => $until && (! $from || $until >= $from) ? $until : null,
            ];
        }
        // A rule for certain countries is checked before one for everyone.
        usort($out, fn ($a, $b) => ($a['countries'] === []) <=> ($b['countries'] === []));

        return $out;
    }

    /** "us, GB; in" or ['US'] → ['US', 'GB', 'IN']. */
    public static function countryCodes(mixed $value): array
    {
        $parts = is_array($value) ? $value : preg_split('/[\s,;]+/', (string) $value);

        return array_values(array_filter(array_map(fn ($c) => strtoupper(trim((string) $c)), $parts), fn ($c) => $c !== ''));
    }

    public static function validCountry(string $code): bool
    {
        return preg_match('/^[A-Z]{2}$/', $code) && GeoIp::countryName($code) !== $code;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) ? $value : null;
    }
}
