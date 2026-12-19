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
     * Page checkers and store crawlers that run the storefront's JavaScript (so the web pixel too)
     * and aren't in the website's crawler list. Matched on the user agent, case ignored.
     */
    public const CHECKERS = [
        'Google Shopping (Storebot)' => ['storebot-google'],
        'Google Ads checker' => ['adsbot-google', 'mediapartners-google'],
        'Google Inspection Tool' => ['google-inspectiontool'],
        'Google page renderer' => ['google-pagerenderer', 'google-read-aloud', 'google-adwords-instant'],
        'Lighthouse (PageSpeed)' => ['lighthouse', 'pagespeed'],
        'GTmetrix' => ['gtmetrix'],
        'Pingdom' => ['pingdom'],
        'WebPageTest' => ['ptst/', 'webpagetest'],
        'UptimeRobot' => ['uptimerobot'],
        'Site24x7' => ['site24x7'],
        'Bing preview' => ['bingpreview'],
        // Meta's crawlers for Facebook and Instagram shopping send an ordinary Chrome user agent plus these.
        'Meta web indexer' => ['meta-webindexer'],
        'Meta ads checker' => ['meta-externalads', 'facebookcatalog'],
    ];

    /**
     * Whether a web pixel request comes from a bot: [name, group] or null for a person's browser.
     * Uses the website's crawler list (search engines, AI, SEO tools, scrapers, headless browsers,
     * link previews) plus the page checkers above. A bot that sends an ordinary browser's user agent
     * can't be told apart here.
     */
    public static function bot(?string $agent): ?array
    {
        $agent = trim((string) $agent);
        $lower = strtolower($agent);
        foreach (self::CHECKERS as $name => $parts) {
            foreach ($parts as $part) {
                if (str_contains($lower, $part)) {
                    return [$name, 'checkers'];
                }
            }
        }
        $bot = \App\Support\Crawlers::identify($agent);
        // Any other crawler that names itself with a "+http…" info link (no browser does), e.g.
        // "(compatible; example-indexer/1.1; +https://example.com/bot)".
        if (! $bot && preg_match('#compatible;\s*([A-Za-z][\w.\-]{1,40})/[\d.]+[^)]*\+https?://#i', $agent, $m)) {
            return [$m[1], 'other'];
        }
        // "CUBOT" is a phone brand, not a bot.
        if ($bot && $bot[1] === 'other' && strtolower($bot[0]) === 'cubot') {
            return null;
        }

        return $bot;
    }

    /**
     * Counts one pixel request from a bot (left out of every report): its visits (session starts),
     * page views and events, per bot and day.
     *
     * @param  array  $events  the request's pixel events
     */
    public static function recordBot(int $storeId, array $bot, array $events, string $agent, string $tz = 'UTC'): void
    {
        $visits = count(array_filter($events, fn ($e) => ($e['k'] ?? null) === 's'));
        $pages = count(array_filter($events, fn ($e) => ($e['n'] ?? null) === 'page_viewed'));
        $key = ['store_id' => $storeId, 'day' => now($tz)->toDateString(), 'bot' => mb_substr($bot[0], 0, 80)];
        $counts = ['user_agent' => mb_substr($agent, 0, 255), 'last_seen_at' => now()];
        $updated = DB::table('analytics_bot_visits')->where($key)->update($counts + [
            'visits' => DB::raw('visits + '.$visits), 'pageviews' => DB::raw('pageviews + '.$pages), 'events' => DB::raw('events + '.count($events)),
        ]);
        if (! $updated) {
            DB::table('analytics_bot_visits')->insertOrIgnore($key + $counts + ['bot_group' => $bot[1], 'visits' => $visits, 'pageviews' => $pages, 'events' => count($events)]);
        }
    }

    /** A visit ends after this long without activity (Shopify's rule, and the pixel's). */
    public const IDLE_MINUTES = 30;

    /**
     * The visit a pixel session id belongs to. The pixel keeps its id per browser tab, so a product
     * opened in a new tab arrives with a new id: it joins the visitor's visit that was active in
     * the last 30 minutes, if there is one. Otherwise the id is its own (new) visit.
     */
    public static function current(int $storeId, string $visitorId, string $sessionId): string
    {
        $visits = fn () => DB::table('analytics_sessions')->where('store_id', $storeId);
        if ($visits()->where('session_id', $sessionId)->exists()) {
            return $sessionId;
        }

        return $visits()->where('visitor_id', $visitorId)->where('last_at', '>=', now()->subMinutes(self::IDLE_MINUTES))
            ->where('session_id', 'not like', 'order-%')->orderByDesc('last_at')->value('session_id') ?? $sessionId;
    }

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

    /**
     * Builds visits from events recorded before visits existed (started by the cutoff), a batch of
     * sessions at a time, with grouped queries. Each batch replaces the visits it builds, so a run
     * that stops halfway can simply run again. Returns the cursor to continue from, or null when done.
     */
    public static function backfill(Carbon $cutoff, ?string $cursor, int $limit = 2000): ?string
    {
        $keys = DB::table('analytics_events')->whereNotNull('session_id')->where('occurred_at', '<=', $cutoff)
            ->when($cursor !== null, fn ($q) => $q->where('session_id', '>', $cursor))
            ->select('session_id')->distinct()->orderBy('session_id')->limit($limit)->pluck('session_id');
        if ($keys->isEmpty()) {
            self::backfillOrders($cutoff);

            return null;
        }
        $rows = DB::table('analytics_events')->whereIn('session_id', $keys->all())->whereNotIn('event', ['line', 'attributed'])
            ->selectRaw("store_id, session_id, max(visitor_id) as visitor_id, max(customer_id) as customer_id, min(occurred_at) as started_at, max(occurred_at) as last_at,
                sum(case when name = 'page_viewed' then 1 else 0 end) as pageviews, count(*) as events,
                sum(case when event = 'order' then 1 else 0 end) as orders, coalesce(sum(case when event = 'order' then value else 0 end), 0) as revenue,
                max(source) as source, max(medium) as medium, max(campaign) as campaign, max(device) as device, max(country) as country, max(channel) as channel,
                min(path) as path")
            ->groupBy('store_id', 'session_id')->get();
        DB::transaction(function () use ($rows, $keys) {
            DB::table('analytics_sessions')->whereIn('session_id', $keys->all())->delete();
            foreach ($rows->chunk(200) as $chunk) {
                DB::table('analytics_sessions')->insert($chunk->map(function ($r) {
                    $duration = (int) Carbon::parse($r->started_at)->diffInSeconds(Carbon::parse($r->last_at), true);

                    return [
                        'store_id' => $r->store_id, 'session_id' => $r->session_id, 'visitor_id' => $r->visitor_id, 'customer_id' => $r->customer_id,
                        'started_at' => $r->started_at, 'last_at' => $r->last_at, 'duration' => $duration,
                        'landing_path' => $r->path, 'exit_path' => null,
                        'channel' => $r->channel ?: Channels::of($r->source, $r->medium),
                        'source' => $r->source, 'medium' => $r->medium, 'campaign' => $r->campaign, 'device' => $r->device, 'country' => $r->country,
                        'pageviews' => (int) $r->pageviews, 'events' => (int) $r->events, 'orders' => (int) $r->orders, 'revenue' => round((float) $r->revenue, 2),
                        'engaged' => (int) $r->orders > 0 || (int) $r->pageviews >= 2 || $duration >= self::ENGAGED_SECONDS,
                        'is_new' => false,
                    ];
                })->values()->all());
            }
        });

        return (string) $keys->last();
    }

    /** Orders recorded without a visit (older tracking) get one of their own. */
    private static function backfillOrders(Carbon $cutoff): void
    {
        DB::table('analytics_events')->where('event', 'order')->whereNull('session_id')->whereNotNull('visitor_id')->whereNotNull('order_ref')
            ->where('occurred_at', '<=', $cutoff)->orderBy('id')->chunk(500, function ($orders) {
                DB::table('analytics_sessions')->insertOrIgnore($orders->map(fn ($o) => [
                    'store_id' => $o->store_id, 'session_id' => 'order-'.substr(md5((string) $o->order_ref), 0, 20), 'visitor_id' => $o->visitor_id,
                    'customer_id' => $o->customer_id, 'started_at' => $o->occurred_at, 'last_at' => $o->occurred_at, 'duration' => 0,
                    'channel' => $o->channel ?: Channels::of($o->source, $o->medium), 'source' => $o->source, 'medium' => $o->medium, 'campaign' => $o->campaign,
                    'device' => $o->device, 'country' => $o->country, 'pageviews' => 0, 'events' => 1, 'orders' => 1, 'revenue' => round((float) $o->value, 2),
                    'engaged' => true, 'is_new' => false,
                ])->all());
            });
    }

    /** Marks each visitor's first visit as new (after a backfill). */
    public static function markNew(): void
    {
        DB::table('analytics_sessions')->whereNotNull('visitor_id')->update(['is_new' => false]);
        DB::statement('update analytics_sessions set is_new = true where id in (select min(s.id) from analytics_sessions s
            where s.visitor_id is not null and s.started_at = (select min(t.started_at) from analytics_sessions t where t.store_id = s.store_id and t.visitor_id = s.visitor_id)
            group by s.store_id, s.visitor_id)');
    }

    /** Builds every visit again from the recorded events (tests and repairs). */
    public static function rebuild(): void
    {
        $cursor = null;
        DB::table('analytics_sessions')->delete();
        do {
            $cursor = self::backfill(now()->addMinute(), $cursor);
        } while ($cursor !== null);
        self::markNew();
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
