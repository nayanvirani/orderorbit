<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Seasonal looks for the public website (decorations and a festive palette over the normal design).
 * Preview one with ?season=christmas (kept for that browser by a cookie until ?season=off);
 * everyone sees it once it's switched on (platform_settings "site_season").
 */
class SiteSeason
{
    public const SEASONS = ['christmas' => 'Christmas (Silent Night)'];

    private const COOKIE = 'oo_site_season';

    public static function current(): ?string
    {
        $request = request();
        if ($request->attributes->has('site_season')) {
            return $request->attributes->get('site_season');
        }
        $season = self::resolve();
        $request->attributes->set('site_season', $season);

        return $season;
    }

    private static function resolve(): ?string
    {
        $asked = request()->query('season');
        if (is_string($asked)) {
            if (isset(self::SEASONS[$asked])) {
                Cookie::queue(self::COOKIE, $asked, 60 * 24 * 7);

                return $asked;
            }
            Cookie::queue(Cookie::forget(self::COOKIE));
            if ($asked === 'off') {
                return null;
            }
        } else {
            $preview = request()->cookie(self::COOKIE);
            if (is_string($preview) && isset(self::SEASONS[$preview])) {
                return $preview;
            }
        }

        return self::live();
    }

    /** The season everyone sees, if one is switched on. */
    public static function live(): ?string
    {
        try {
            $value = Cache::remember('site-season', 300, fn () => (string) DB::table('platform_settings')->where('key', 'site_season')->value('value'));
        } catch (Throwable) {
            return null;
        }
        $value = trim((string) json_decode($value ?: '""', true) ?: $value, '"');

        return isset(self::SEASONS[$value]) ? $value : null;
    }

    /** Switches a season on for everyone (or off with null). */
    public static function setLive(?string $season): void
    {
        $season = isset(self::SEASONS[(string) $season]) ? $season : null;
        DB::table('platform_settings')->updateOrInsert(['key' => 'site_season'], ['value' => json_encode($season), 'updated_at' => now(), 'created_at' => now()]);
        Cache::forget('site-season');
    }

    public static function previewing(): bool
    {
        return self::current() !== null && self::current() !== self::live();
    }
}
