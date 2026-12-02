<?php

namespace App\Services\Analytics;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Visits (analytics_sessions): one row per session, updated as its events arrive. Landing and exit
 * page, channel, device, browser, system, screen, country, pages, time, orders and revenue.
 */
class Sessions
{
    /** A visit counts as engaged after this many seconds, 2+ pages, or an order. */
    public const ENGAGED_SECONDS = 10;

    /**
     * Records one event in its visit.
     *
     * @param  array  $event  the stored event's columns (store_id, session_id, visitor_id, occurred_at, name, event, path, …)
     * @param  array  $client  browser, os, screen from the session's first message
     */
    public static function touch(array $event, array $client = []): void
    {
        // An order recorded without a visit (older tracking) still gets one, so the buyer shows.
        if (empty($event['session_id']) && ($event['event'] ?? null) === 'order' && ! empty($event['visitor_id']) && ! empty($event['order_ref'])) {
            $event['session_id'] = 'order-'.substr(md5((string) $event['order_ref']), 0, 20);
        }
        if (empty($event['session_id']) || empty($event['store_id'])) {
            return;
        }
        $at = Carbon::parse($event['occurred_at'] ?? now());
        $page = ($event['name'] ?? null) === 'page_viewed';
        $order = ($event['event'] ?? null) === 'order';
        $key = ['store_id' => $event['store_id'], 'session_id' => $event['session_id']];

        $row = DB::table('analytics_sessions')->where($key)->first();
        if (! $row) {
            $isNew = empty($event['visitor_id']) || ! DB::table('analytics_sessions')->where('store_id', $event['store_id'])->where('visitor_id', $event['visitor_id'])->exists();
            try {
                DB::table('analytics_sessions')->insert($key + [
                    'visitor_id' => $event['visitor_id'] ?? null, 'customer_id' => $event['customer_id'] ?? null,
                    'started_at' => $at, 'last_at' => $at, 'duration' => 0,
                    'landing_path' => $event['path'] ?? null, 'exit_path' => $page ? ($event['path'] ?? null) : null,
                    'channel' => $event['channel'] ?? Channels::of($event['source'] ?? null, $event['medium'] ?? null),
                    'source' => $event['source'] ?? null, 'medium' => $event['medium'] ?? null, 'campaign' => $event['campaign'] ?? null,
                    'device' => $event['device'] ?? null, 'country' => $event['country'] ?? null,
                    'browser' => $client['browser'] ?? null, 'os' => $client['os'] ?? null, 'screen' => $client['screen'] ?? null,
                    'pageviews' => $page ? 1 : 0, 'events' => 1, 'orders' => $order ? 1 : 0, 'revenue' => $order ? (float) ($event['value'] ?? 0) : 0,
                    'engaged' => $order, 'is_new' => $isNew,
                ]);

                return;
            } catch (UniqueConstraintViolationException) {
                $row = DB::table('analytics_sessions')->where($key)->first();
            }
        }

        $started = Carbon::parse($row->started_at);
        $last = Carbon::parse($row->last_at)->max($at);
        $pageviews = $row->pageviews + ($page ? 1 : 0);
        $orders = $row->orders + ($order ? 1 : 0);
        $duration = (int) $started->diffInSeconds($last, true);
        DB::table('analytics_sessions')->where('id', $row->id)->update(array_filter([
            'last_at' => $last,
            'duration' => $duration,
            'exit_path' => $page && ! empty($event['path']) ? $event['path'] : null,
            'landing_path' => $row->landing_path === null && ! empty($event['path']) ? $event['path'] : null,
            'customer_id' => $row->customer_id === null ? ($event['customer_id'] ?? null) : null,
            'country' => $row->country === null ? ($event['country'] ?? null) : null,
            'browser' => $row->browser === null ? ($client['browser'] ?? null) : null,
            'os' => $row->os === null ? ($client['os'] ?? null) : null,
            'screen' => $row->screen === null ? ($client['screen'] ?? null) : null,
        ], fn ($v) => $v !== null) + [
            'pageviews' => $pageviews,
            'events' => $row->events + 1,
            'orders' => $orders,
            'revenue' => (float) $row->revenue + ($order ? (float) ($event['value'] ?? 0) : 0),
            'engaged' => $orders > 0 || $pageviews >= 2 || $duration >= self::ENGAGED_SECONDS,
        ]);
    }

    /** Builds the visits of every store (or one) from their recorded events. */
    public static function rebuild(?int $storeId = null, ?int $fromId = null, ?int $untilId = null): void
    {
        $query = DB::table('analytics_events')->where(fn ($q) => $q->whereNotNull('session_id')->orWhere('event', 'order'))->where('event', '!=', 'attributed')
            ->when($storeId, fn ($q) => $q->where('store_id', $storeId))
            ->when($fromId, fn ($q) => $q->where('id', '>', $fromId))
            ->when($untilId, fn ($q) => $q->where('id', '<=', $untilId));
        $query->orderBy('id')->chunk(2000, function ($events) {
            foreach ($events as $e) {
                if ($e->event !== 'line') {
                    self::touch((array) $e);
                }
            }
        });
    }

    /** Browser and system from a user agent; nothing else of it is kept. */
    public static function client(?string $ua, mixed $width = null): array
    {
        $ua = (string) $ua;
        $browser = $ua === '' ? null : match (true) {
            (bool) preg_match('/Instagram/i', $ua) => 'Instagram app',
            (bool) preg_match('/FBAN|FBAV|FB_IAB/i', $ua) => 'Facebook app',
            (bool) preg_match('/TikTok|musical_ly|BytedanceWebview/i', $ua) => 'TikTok app',
            (bool) preg_match('/Pinterest/i', $ua) => 'Pinterest app',
            (bool) preg_match('/Edg(e|A|iOS)?\//', $ua) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $ua) => 'Opera',
            (bool) preg_match('/SamsungBrowser/', $ua) => 'Samsung Internet',
            (bool) preg_match('/Firefox\/|FxiOS/', $ua) => 'Firefox',
            (bool) preg_match('/CriOS|Chrome\//', $ua) => 'Chrome',
            (bool) preg_match('/Safari\//', $ua) => 'Safari',
            default => 'Other',
        };
        $os = $ua === '' ? null : match (true) {
            (bool) preg_match('/iPhone|iPad|iPod/', $ua) => 'iOS',
            (bool) preg_match('/Android/', $ua) => 'Android',
            (bool) preg_match('/Windows/', $ua) => 'Windows',
            (bool) preg_match('/CrOS/', $ua) => 'ChromeOS',
            (bool) preg_match('/Mac OS X|Macintosh/', $ua) => 'macOS',
            (bool) preg_match('/Linux/', $ua) => 'Linux',
            default => 'Other',
        };
        $w = is_numeric($width) ? (int) $width : 0;
        $screen = $w <= 0 ? null : match (true) {
            $w < 480 => 'Under 480',
            $w < 768 => '480–767',
            $w < 1024 => '768–1023',
            $w < 1440 => '1024–1439',
            $w < 1920 => '1440–1919',
            default => '1920+',
        };

        return array_filter(['browser' => $browser, 'os' => $os, 'screen' => $screen]);
    }

    /** The country of a browser time zone ("Asia/Kolkata" → IN), for visitors whose market isn't known. */
    public static function countryOf(mixed $tz): ?string
    {
        if (! is_string($tz) || ! preg_match('#^[A-Za-z_]+(/[A-Za-z0-9_\-+]+){1,2}$#', $tz)) {
            return null;
        }
        try {
            $code = (new \DateTimeZone($tz))->getLocation()['country_code'] ?? null;
        } catch (\Throwable) {
            return null;
        }

        return is_string($code) && preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }

    /**
     * A page path as reports show it: no query, no language prefix kept as is, private parts
     * (checkout and order tokens, account pages) collapsed.
     */
    public static function path(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }
        $path = mb_strtolower((string) (parse_url($path, PHP_URL_PATH) ?: '/'));
        $path = '/'.trim($path, '/');

        return mb_substr(match (true) {
            (bool) preg_match('#/checkouts?(/|$)#', $path) => '/checkout',
            (bool) preg_match('#^(/[a-z]{2}(-[a-z]{2})?)?/account#', $path) => '/account',
            (bool) preg_match('#/orders/[a-z0-9]+#', $path) => '/order-status',
            (bool) preg_match('#/(thank[_-]you|thank_you)#', $path) => '/thank-you',
            default => $path,
        }, 0, 300);
    }
}
