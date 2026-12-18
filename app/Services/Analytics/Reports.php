<?php

namespace App\Services\Analytics;

use App\Models\Store;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Insights reports (advanced analytics), like Google Analytics: a date range compared with the
 * previous one, filters shared by every report, and visits (analytics_sessions) or events
 * (analytics_events) counted by a dimension. Shoppers who allow analytics only. Days follow the
 * store's time zone (Shopify's), times are stored in UTC.
 */
class Reports
{
    public const RANGES = ['today' => 'Today', 'yesterday' => 'Yesterday', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days', '12m' => '12 months', 'custom' => 'Custom'];

    /** Filters shared by every report: query key => column (on visits and events alike). */
    public const FILTERS = ['device' => 'device', 'country' => 'country', 'channel' => 'channel', 'source' => 'source', 'campaign' => 'campaign'];

    public const DEVICES = ['mobile' => 'Phone', 'desktop' => 'Computer', 'tablet' => 'Tablet'];

    public Carbon $from;

    public Carbon $to;

    public Carbon $prevFrom;

    public Carbon $prevTo;

    public string $range = '30d';

    public bool $compare = true;

    public array $filters = [];

    /** The store's time zone: days and ranges start at its midnight, as in Shopify's reports. */
    public string $tz = 'UTC';

    public function __construct(public readonly Store $store) {}

    public static function fromRequest(Store $store, Request $request): self
    {
        $r = new self($store);
        $r->tz = self::zone($store);
        $r->range = array_key_exists((string) $request->query('range'), self::RANGES) ? (string) $request->query('range') : '30d';
        // Ranges are worked out in the store's time zone, then kept in UTC (how times are stored).
        $today = now($r->tz)->startOfDay()->utc();
        [$r->from, $r->to] = match ($r->range) {
            'today' => [$today->copy(), now()],
            'yesterday' => [$today->copy()->subDay(), $today->copy()->subSecond()],
            '7d' => [$today->copy()->subDays(6), now()],
            '90d' => [$today->copy()->subDays(89), now()],
            '12m' => [$today->copy()->subMonths(12)->addDay(), now()],
            'custom' => self::custom($request, $r->tz),
            default => [$today->copy()->subDays(29), now()],
        };
        $span = $r->from->diffInSeconds($r->to, true);
        $r->prevTo = $r->from->copy()->subSecond();
        $r->prevFrom = $r->prevTo->copy()->subSeconds((int) $span);
        $r->compare = $request->query('compare') !== '0';
        $r->filters = array_filter(array_intersect_key((array) $request->query('f', []), self::FILTERS), fn ($v) => is_string($v) && $v !== '' && mb_strlen($v) <= 100);

        return $r;
    }

    private static function custom(Request $request, string $tz = 'UTC'): array
    {
        $parse = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? Carbon::parse($v, $tz) : null;
        $from = $parse($request->query('from')) ?? now($tz)->subDays(29)->startOfDay();
        $to = ($parse($request->query('to')) ?? now())->endOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        // Up to 13 months (what's kept).
        if ($from->diffInDays($to) > 400) {
            $from = $to->copy()->subDays(400)->startOfDay();
        }

        return [$from->startOfDay()->utc(), $to->min(now())->utc()];
    }

    /** The store's IANA time zone (from Shopify), UTC when unknown. */
    public static function zone(Store $store): string
    {
        $tz = (string) $store->timezone;

        return $tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true) ? $tz : 'UTC';
    }

    /** A date in the store's time zone, as text. */
    private function local(Carbon $at): string
    {
        return $at->copy()->setTimezone($this->tz)->toDateString();
    }

    /** SQL for the store-time-zone date of a UTC timestamp column (today's offset, so a DST change shifts by an hour). */
    private function localDate(string $column): string
    {
        $sec = (int) now($this->tz)->utcOffset() * 60;
        if ($sec === 0) {
            return "date({$column})";
        }

        return match (DB::connection()->getDriverName()) {
            'pgsql' => "date({$column} + interval '{$sec} seconds')",
            'mysql', 'mariadb' => "date(date_add({$column}, interval {$sec} second))",
            default => "date({$column}, '".($sec > 0 ? '+' : '')."{$sec} seconds')",
        };
    }

    /** What the page shows of the period. */
    public function describe(): array
    {
        return [
            'range' => $this->range, 'ranges' => self::RANGES, 'compare' => $this->compare,
            'from' => $this->local($this->from), 'to' => $this->local($this->to),
            'prevFrom' => $this->local($this->prevFrom), 'prevTo' => $this->local($this->prevTo),
            'tz' => $this->tz,
            'filters' => (object) $this->filters,
        ];
    }

    // ------------------------------------------------------------------ queries

    public function visits(bool $previous = false): Builder
    {
        return $this->filtered(DB::table('analytics_sessions')->where('store_id', $this->store->id)
            ->whereBetween('started_at', $previous ? [$this->prevFrom, $this->prevTo] : [$this->from, $this->to]));
    }

    public function events(bool $previous = false): Builder
    {
        return $this->filtered(DB::table('analytics_events')->where('store_id', $this->store->id)
            ->whereBetween('occurred_at', $previous ? [$this->prevFrom, $this->prevTo] : [$this->from, $this->to]));
    }

    private function filtered(Builder $q): Builder
    {
        foreach ($this->filters as $key => $value) {
            $q->where(self::FILTERS[$key], match ($key) {
                'country' => strtoupper($value),
                'source', 'campaign' => mb_strtolower($value),
                default => $value,
            });
        }

        return $q;
    }

    /** The metrics of a set of visits. */
    private const METRICS_SQL = 'count(*) as sessions, count(distinct visitor_id) as users,
        count(distinct case when is_new then visitor_id end) as new_users,
        sum(case when engaged then 1 else 0 end) as engaged, coalesce(sum(duration), 0) as seconds,
        coalesce(sum(pageviews), 0) as pageviews, sum(case when orders > 0 then 1 else 0 end) as converted,
        coalesce(sum(orders), 0) as orders, coalesce(sum(revenue), 0) as revenue';

    public static function metrics(?object $r): array
    {
        $sessions = (int) ($r->sessions ?? 0);
        $users = (int) ($r->users ?? 0);
        $orders = (int) ($r->orders ?? 0);
        $revenue = round((float) ($r->revenue ?? 0), 2);

        return [
            'users' => $users,
            'new_users' => (int) ($r->new_users ?? 0),
            'sessions' => $sessions,
            'engagement_rate' => $sessions ? round(100 * (int) $r->engaged / $sessions, 1) : 0,
            'engagement_time' => $users ? (int) round((int) $r->seconds / $users) : 0,
            'views_per_session' => $sessions ? round((int) $r->pageviews / $sessions, 2) : 0,
            'pageviews' => (int) ($r->pageviews ?? 0),
            'conversion_rate' => $sessions ? round(100 * (int) $r->converted / $sessions, 2) : 0,
            'orders' => $orders,
            'revenue' => $revenue,
            'aov' => $orders ? round($revenue / $orders, 2) : 0,
            'revenue_per_user' => $users ? round($revenue / $users, 2) : 0,
        ];
    }

    /** Headline numbers with the previous period. */
    public function kpis(): array
    {
        $now = self::metrics($this->visits()->selectRaw(self::METRICS_SQL)->first());
        $prev = self::metrics($this->visits(true)->selectRaw(self::METRICS_SQL)->first());

        return ['now' => $now, 'prev' => $prev];
    }

    /**
     * Bot visits left out of the reports in the period, per bot: [label, group, visits, pageviews, user_agent],
     * most visits first. Report filters don't apply: bots have no channel, device or country.
     */
    public function bots(int $limit = 20): array
    {
        $groups = ['checkers' => 'Page checker', 'search' => 'Search engine', 'ai' => 'AI crawler', 'seo' => 'SEO tool', 'scrapers' => 'Scraper or headless browser', 'previews' => 'Link preview', 'other' => 'Other bot'];

        return DB::table('analytics_bot_visits')->where('store_id', $this->store->id)
            ->whereBetween('day', [$this->local($this->from), $this->local($this->to)])
            ->groupBy('bot')
            ->selectRaw('bot, max(bot_group) as bot_group, sum(visits) as visits, sum(pageviews) as pageviews, max(user_agent) as user_agent')
            ->orderByDesc('visits')->orderBy('bot')->limit($limit)->get()
            ->map(fn ($r) => ['label' => $r->bot, 'group' => $groups[$r->bot_group] ?? 'Other bot', 'visits' => (int) $r->visits, 'pageviews' => (int) $r->pageviews, 'user_agent' => $r->user_agent])
            ->all();
    }

    /** Every metric for each day of the period (and of the previous one, day by day). */
    public function daily(): array
    {
        $days = $this->days($this->from, $this->to);
        $read = fn (bool $previous) => $this->visits($previous)->selectRaw($this->localDate('started_at').' as day, '.self::METRICS_SQL)->groupBy('day')->get()
            ->keyBy(fn ($r) => substr((string) $r->day, 0, 10));
        $now = $read(false);
        $prev = $read(true);
        $prevDays = $this->days($this->prevFrom, $this->prevTo);

        return [
            'days' => $days,
            'now' => array_map(fn ($d) => self::metrics($now[$d] ?? null), $days),
            // Day by day against the same position in the previous period.
            'prev' => array_slice(array_pad(array_map(fn ($d) => self::metrics($prev[$d] ?? null), $prevDays), -count($days), self::metrics(null)), -count($days)),
        ];
    }

    private function days(Carbon $from, Carbon $to): array
    {
        $out = [];
        $end = $to->copy()->setTimezone($this->tz);
        for ($d = $from->copy()->setTimezone($this->tz)->startOfDay(); $d->lte($end) && count($out) < 400; $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }

    /**
     * Visits counted by a dimension (channel, source, landing page, country, device, browser…),
     * with the previous period's sessions for the change.
     */
    public function byVisit(string $dimension, int $limit = 100, ?callable $scope = null): array
    {
        $expr = self::DIMENSIONS[$dimension] ?? null;
        if (! $expr) {
            return [];
        }
        $scope ??= fn ($q) => $q;
        $rows = $scope($this->visits())->selectRaw("{$expr} as dim, ".self::METRICS_SQL)->groupByRaw($expr)->orderByDesc('sessions')->limit($limit)->get();
        $prev = $scope($this->visits(true))->selectRaw("{$expr} as dim, count(*) as sessions")->groupByRaw($expr)->pluck('sessions', 'dim');

        return $rows->map(fn ($r) => ['key' => $r->dim === null ? null : (string) $r->dim, 'label' => $this->label($dimension, $r->dim)] + self::metrics($r) + ['prev_sessions' => (int) ($prev[$r->dim] ?? 0)])->all();
    }

    public function totals(?callable $scope = null): array
    {
        $scope ??= fn ($q) => $q;

        return self::metrics($scope($this->visits())->selectRaw(self::METRICS_SQL)->first());
    }

    /** Visit dimensions: key => SQL. */
    public const DIMENSIONS = [
        'channel' => 'channel',
        'source_medium' => "coalesce(source, 'direct') || ' / ' || coalesce(medium, '(none)')",
        'source' => "coalesce(source, 'direct')",
        'medium' => "coalesce(medium, '(none)')",
        'campaign' => 'campaign',
        'landing' => 'landing_path',
        'country' => 'country',
        'device' => 'device',
        'browser' => 'browser',
        'os' => 'os',
        'screen' => 'screen',
        'visitor' => "case when is_new then 'new' else 'returning' end",
    ];

    public function label(string $dimension, mixed $value): string
    {
        if ($value === null || $value === '') {
            return match ($dimension) {
                'campaign' => '(no campaign)', 'landing' => '(not recorded)', 'country' => 'Unknown',
                'browser', 'os', 'screen', 'device' => 'Unknown', default => '(not set)',
            };
        }

        return match ($dimension) {
            'country' => self::countryName((string) $value),
            'device' => self::DEVICES[$value] ?? (string) $value,
            'visitor' => $value === 'new' ? 'New' : 'Returning',
            default => (string) $value,
        };
    }

    public static function countryName(string $code): string
    {
        $name = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$code, 'en') : '';
        if ($name && $name !== $code) {
            return $name;
        }
        // Without the intl extension: the country list Carbon ships.
        static $regions = null;
        $regions ??= (function () {
            $file = base_path('vendor/nesbot/carbon/src/Carbon/List/regions.php');

            return is_file($file) ? (array) require $file : [];
        })();

        return $regions[strtoupper($code)] ?? $code;
    }

    // ------------------------------------------------------------------ pages, search, products

    /** Page paths: views, users, entrances (visits that started there) and exits. */
    public function pages(int $limit = 100): array
    {
        $rows = $this->events()->where('name', 'page_viewed')->whereNotNull('path')
            ->selectRaw('path, page_type, count(*) as views, count(distinct visitor_id) as users')->groupBy('path', 'page_type')
            ->orderByDesc('views')->limit($limit)->get();
        $paths = $rows->pluck('path')->all();
        $entrances = $paths ? $this->visits()->whereIn('landing_path', $paths)->selectRaw('landing_path as p, count(*) as n')->groupBy('landing_path')->pluck('n', 'p') : collect();
        $exits = $paths ? $this->visits()->whereIn('exit_path', $paths)->selectRaw('exit_path as p, count(*) as n')->groupBy('exit_path')->pluck('n', 'p') : collect();
        $titles = $this->titles($paths);

        return $rows->map(fn ($r) => [
            'key' => $r->path, 'label' => $titles[$r->path] ?? (Events::PAGE_TYPES[$r->page_type] ?? 'Page'), 'path' => $r->path,
            'views' => (int) $r->views, 'users' => (int) $r->users, 'entrances' => (int) ($entrances[$r->path] ?? 0),
            'exit_rate' => $r->views ? round(100 * (int) ($exits[$r->path] ?? 0) / (int) $r->views, 1) : 0,
        ])->all();
    }

    /** Names for product and collection pages, from the product and collection views on them. */
    private function titles(array $paths): array
    {
        if (! $paths) {
            return [];
        }

        return DB::table('analytics_events')->where('store_id', $this->store->id)->whereIn('path', $paths)
            ->whereIn('name', ['product_viewed', 'collection_viewed'])->whereNotNull('label')
            ->where('occurred_at', '>=', $this->from->copy()->subDays(30))
            ->selectRaw('path, max(label) as title')->groupBy('path')->pluck('title', 'path')->all()
            + array_fill_keys(array_filter($paths, fn ($p) => $p === '/'), 'Home');
    }

    /** What shoppers searched for: searches, people, share with no results, visits that ordered. */
    public function searches(int $limit = 100): array
    {
        $rows = $this->events()->where('name', 'search_submitted')->whereNotNull('label')
            ->orderByDesc('occurred_at')->limit(20000)->get(['label', 'visitor_id', 'session_id', 'properties']);
        $ordered = $rows->pluck('session_id')->filter()->unique()->chunk(1000)
            ->flatMap(fn ($c) => DB::table('analytics_sessions')->where('store_id', $this->store->id)->whereIn('session_id', $c->all())->where('orders', '>', 0)->pluck('session_id'))
            ->flip();

        return $rows->groupBy(fn ($r) => mb_strtolower(trim($r->label)))->map(function ($g, $term) use ($ordered) {
            $known = $g->map(fn ($r) => json_decode((string) $r->properties, true)['results'] ?? null)->filter(fn ($v) => $v !== null);

            return [
                'key' => $term, 'label' => $term, 'searches' => $g->count(), 'users' => $g->pluck('visitor_id')->filter()->unique()->count(),
                'no_results' => $known->count() ? round(100 * $known->filter(fn ($v) => (int) $v === 0)->count() / $known->count(), 1) : null,
                'ordered' => $g->pluck('session_id')->filter()->unique()->filter(fn ($s) => isset($ordered[$s]))->count(),
            ];
        })->sortByDesc('searches')->take($limit)->values()->all();
    }

    /** Each product from views to purchase. */
    public function products(int $limit = 100): array
    {
        $views = $this->events()->where('name', 'product_viewed')->whereNotNull('product_id')
            ->selectRaw('product_id, max(label) as title, count(*) as views, count(distinct session_id) as view_sessions')->groupBy('product_id')
            ->orderByDesc('views')->limit($limit * 2)->get()->keyBy('product_id');
        $adds = $this->events()->where('name', 'product_added_to_cart')->whereNotNull('product_id')
            ->selectRaw('product_id, max(label) as title, coalesce(sum(quantity), 0) as qty, count(distinct session_id) as add_sessions')->groupBy('product_id')->get()->keyBy('product_id');
        $bought = $this->events()->where('event', 'line')->whereNotNull('product_id')
            ->selectRaw('product_id, max(label) as title, coalesce(sum(quantity), 0) as qty, count(distinct order_ref) as orders, coalesce(sum(value), 0) as revenue')->groupBy('product_id')->get()->keyBy('product_id');

        return collect($views->keys())->merge($bought->keys())->unique()->map(function ($id) use ($views, $adds, $bought) {
            $v = $views[$id] ?? null;
            $a = $adds[$id] ?? null;
            $b = $bought[$id] ?? null;
            $vs = (int) ($v->view_sessions ?? 0);

            return [
                'key' => (string) $id, 'label' => $v->title ?? $a->title ?? $b->title ?? "Product {$id}",
                'views' => (int) ($v->views ?? 0),
                'cart_rate' => $vs ? round(100 * min($vs, (int) ($a->add_sessions ?? 0)) / $vs, 1) : null,
                'added' => (int) ($a->qty ?? 0),
                'orders' => (int) ($b->orders ?? 0),
                'quantity' => (int) ($b->qty ?? 0),
                'buy_rate' => $vs ? round(100 * min($vs, (int) ($b->orders ?? 0)) / $vs, 2) : null,
                'revenue' => round((float) ($b->revenue ?? 0), 2),
            ];
        })->sortByDesc(fn ($r) => [$r['revenue'], $r['views']])->take($limit)->values()->all();
    }

    /** Purchase steps: visits that reached each one, optionally per device. */
    public function checkout(?string $device = null): array
    {
        $steps = ['sessions' => 'Visits', 'product_viewed' => 'Viewed a product', 'product_added_to_cart' => 'Added to cart',
            'checkout_started' => 'Started checkout', 'payment_info_submitted' => 'Added payment info', 'order' => 'Ordered'];
        $visits = $this->visits()->when($device, fn ($q) => $q->where('device', $device))->count();
        $counts = $this->events()->when($device, fn ($q) => $q->where('device', $device))
            ->where(fn ($q) => $q->whereIn('name', array_keys($steps))->orWhere('event', 'order'))
            ->selectRaw("case when event = 'order' then 'order' else name end as step, count(distinct session_id) as n")->groupBy('step')->pluck('n', 'step');
        $out = [];
        $before = null;
        foreach ($steps as $key => $label) {
            // Real counts: a step Shopify didn't report (e.g. payment info) mustn't hide the orders after it.
            $n = $key === 'sessions' ? $visits : (int) ($counts[$key] ?? 0);
            $out[] = ['key' => $key, 'label' => $label, 'count' => $n, 'share' => $visits ? round(100 * $n / $visits, 1) : 0,
                'left' => $before ? round(100 * max(0, 1 - $n / $before), 1) : null];
            $before = $n ?: $before;
        }

        return $out;
    }

    /** Orders and revenue per day (every order recorded, with or without a visit). */
    public function sales(): array
    {
        $rows = $this->events()->where('event', 'order')->selectRaw($this->localDate('occurred_at').' as day, count(*) as orders, coalesce(sum(value), 0) as revenue')
            ->groupBy('day')->get()->keyBy(fn ($r) => substr((string) $r->day, 0, 10));

        return array_map(fn ($d) => ['key' => $d, 'label' => Carbon::parse($d)->format('j M Y'), 'orders' => (int) ($rows[$d]->orders ?? 0),
            'revenue' => round((float) ($rows[$d]->revenue ?? 0), 2),
            'aov' => ($rows[$d]->orders ?? 0) ? round((float) $rows[$d]->revenue / (int) $rows[$d]->orders, 2) : 0], array_reverse($this->days($this->from, $this->to)));
    }

    // ------------------------------------------------------------------ retention, paths, realtime

    /** Weekly groups by first visit: share of each group back in each later week. */
    public function retention(int $weeks = 8): array
    {
        $start = $this->to->copy()->startOfWeek()->subWeeks($weeks - 1);
        $first = DB::table('analytics_sessions')->where('store_id', $this->store->id)->whereNotNull('visitor_id')
            ->selectRaw('visitor_id, min(started_at) as first')->groupBy('visitor_id')
            ->havingRaw('min(started_at) >= ?', [$start])->limit(50000)->pluck('first', 'visitor_id');
        $cohorts = [];
        foreach ($first as $visitor => $at) {
            $cohorts[Carbon::parse($at)->startOfWeek()->toDateString()][] = $visitor;
        }
        ksort($cohorts);
        $out = [];
        foreach ($cohorts as $week => $visitors) {
            $w0 = Carbon::parse($week);
            $back = array_fill(0, $weeks, 0);
            foreach (array_chunk($visitors, 1000) as $chunk) {
                DB::table('analytics_sessions')->where('store_id', $this->store->id)->whereIn('visitor_id', $chunk)->where('started_at', '>=', $w0)
                    ->select('visitor_id', 'started_at')->get()->groupBy('visitor_id')
                    ->each(function ($rows) use ($w0, &$back, $weeks) {
                        $rows->map(fn ($r) => intdiv((int) $w0->diffInDays(Carbon::parse($r->started_at), true), 7))->unique()
                            ->each(function ($i) use (&$back, $weeks) {
                                if ($i < $weeks) {
                                    $back[$i]++;
                                }
                            });
                    });
            }
            $span = (int) floor($w0->diffInDays(now(), true) / 7) + 1;
            $out[] = ['week' => $week, 'label' => $w0->format('j M'), 'users' => count($visitors),
                'rates' => array_map(fn ($i) => $i < $span ? round(100 * $back[$i] / count($visitors), 1) : null, range(0, $weeks - 1))];
        }

        return $out;
    }

    /** The commonest page sequences of visits that ordered (or left with a cart). */
    public function paths(bool $ordered = true, int $limit = 15): array
    {
        $sessions = $this->visits()->when($ordered, fn ($q) => $q->where('orders', '>', 0), fn ($q) => $q->where('orders', 0)
            ->whereIn('session_id', $this->events()->where('name', 'product_added_to_cart')->select('session_id')))
            ->orderByDesc('started_at')->limit(3000)->pluck('session_id');
        $counts = [];
        foreach ($sessions->chunk(500) as $chunk) {
            DB::table('analytics_events')->where('store_id', $this->store->id)->whereIn('session_id', $chunk->all())
                ->where(fn ($q) => $q->where('name', 'page_viewed')->orWhere('event', 'order'))
                ->orderBy('occurred_at')->orderBy('id')->get(['session_id', 'path', 'page_type', 'event'])->groupBy('session_id')
                ->each(function ($rows) use (&$counts, $ordered) {
                    $steps = [];
                    foreach ($rows as $r) {
                        $step = $r->event === 'order' ? '✓ Order' : self::step($r->path, $r->page_type);
                        if ($step !== end($steps)) {
                            $steps[] = $step;
                        }
                        if ($r->event === 'order') {
                            break;
                        }
                    }
                    if (! $ordered) {
                        $steps[] = '✕ Left';
                    }
                    $key = implode(' → ', array_slice($steps, -6));
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                });
        }
        arsort($counts);

        return collect(array_slice($counts, 0, $limit, true))->map(fn ($n, $k) => ['steps' => explode(' → ', $k), 'sessions' => $n])->values()->all();
    }

    private static function step(?string $path, ?string $type): string
    {
        return match ($type) {
            'index' => 'Home', 'cart' => 'Cart', 'checkout' => 'Checkout', 'search' => 'Search', 'account' => 'Account',
            default => $path ? (strlen($path) > 40 ? '…'.substr($path, -38) : $path) : (Events::PAGE_TYPES[$type] ?? 'Page'),
        };
    }

    /** The last 30 minutes. */
    public function realtime(): array
    {
        $since = now()->subMinutes(30);
        $base = fn () => DB::table('analytics_events')->where('store_id', $this->store->id)->where('occurred_at', '>=', $since)->where('event', '!=', 'line');
        $rows = $base()->whereNotNull('visitor_id')->orderBy('occurred_at')->get(['visitor_id', 'session_id', 'occurred_at', 'name', 'event', 'path', 'page_type', 'label', 'country', 'value', 'channel', 'source']);
        $minutes = array_fill(0, 30, []);
        foreach ($rows as $r) {
            $i = 29 - min(29, (int) floor(Carbon::parse($r->occurred_at)->diffInSeconds(now(), true) / 60));
            $minutes[$i][$r->visitor_id] = true;
        }
        $latest = $rows->groupBy('visitor_id')->map(fn ($g) => $g->last());
        $doing = $latest->map(fn ($r) => match (true) {
            $r->event === 'order' => 'Just ordered',
            in_array($r->name, ['checkout_started', 'payment_info_submitted'], true) || $r->page_type === 'checkout' => 'In checkout',
            in_array($r->name, ['cart_viewed', 'product_added_to_cart'], true) || $r->page_type === 'cart' => 'Cart',
            $r->name === 'product_viewed' || $r->page_type === 'product' => 'Viewing a product',
            $r->name === 'collection_viewed' || $r->page_type === 'collection' => 'Browsing collections',
            $r->name === 'search_submitted' || $r->page_type === 'search' => 'Searching',
            $r->page_type === 'index' => 'Home',
            default => 'Other pages',
        })->countBy()->sortDesc();
        $sessions = $rows->pluck('session_id')->filter()->unique();
        $channels = $sessions->isEmpty() ? collect() : DB::table('analytics_sessions')->where('store_id', $this->store->id)->whereIn('session_id', $sessions->take(2000)->all())
            ->selectRaw("coalesce(source, 'direct') || ' / ' || coalesce(medium, '(none)') as sm, count(*) as n")->groupBy('sm')->orderByDesc('n')->limit(8)->pluck('n', 'sm');

        return [
            'visitors' => $latest->count(),
            'minutes' => array_map('count', $minutes),
            'doing' => $doing->map(fn ($n, $k) => ['label' => $k, 'visitors' => $n])->values()->all(),
            'pages' => $latest->pluck('path')->filter()->countBy()->sortDesc()->take(8)->map(fn ($n, $p) => ['label' => $p, 'visitors' => $n])->values()->all(),
            'sources' => $channels->map(fn ($n, $k) => ['label' => $k, 'visitors' => (int) $n])->values()->all(),
            'countries' => $latest->pluck('country')->filter()->countBy()->sortDesc()->take(6)->map(fn ($n, $c) => ['label' => self::countryName($c), 'visitors' => $n])->values()->all(),
            'latest' => $rows->reverse()->filter(fn ($r) => $r->name !== 'session_started')->take(15)->map(fn ($r) => [
                'label' => $r->event === 'order' ? 'Order placed' : Events::label((string) $r->name),
                'detail' => $r->event === 'order' ? null : ($r->label ?: $r->path),
                'value' => $r->event === 'order' || in_array($r->name, ['product_added_to_cart', 'checkout_started'], true) ? (float) $r->value : null,
                'country' => $r->country, 'ago' => (int) Carbon::parse($r->occurred_at)->diffInSeconds(now(), true),
            ])->values()->all(),
        ];
    }

    // ------------------------------------------------------------------ insights

    /** A few plain findings for this period (only when the numbers are big enough to mean something). */
    public function findings(array $kpis, array $channels, array $devices, array $searches, array $products): array
    {
        $out = [];
        $rate = $kpis['now']['conversion_rate'];
        $best = collect($channels)->filter(fn ($c) => $c['sessions'] >= 30 && $c['conversion_rate'] > 0)->sortByDesc('conversion_rate')->first();
        if ($best && $rate > 0 && $best['conversion_rate'] >= 1.5 * $rate) {
            $out[] = ['icon' => '📈', 'title' => "{$best['label']} brings your best shoppers.", 'text' => "{$best['conversion_rate']}% of its visits ordered, against {$rate}% for the store."];
        }
        $d = collect($devices)->keyBy('key');
        if (($d['mobile']['sessions'] ?? 0) >= 30 && ($d['desktop']['sessions'] ?? 0) >= 30 && $d['desktop']['conversion_rate'] > 0
            && $d['mobile']['conversion_rate'] < 0.6 * $d['desktop']['conversion_rate']) {
            $share = $kpis['now']['sessions'] ? round(100 * $d['mobile']['sessions'] / $kpis['now']['sessions']) : 0;
            $out[] = ['icon' => '📱', 'title' => 'Phones order less often than computers.', 'text' => "{$d['mobile']['conversion_rate']}% on phones against {$d['desktop']['conversion_rate']}% on computers; {$share}% of visits are on phones."];
        }
        $miss = collect($searches)->filter(fn ($s) => $s['searches'] >= 5 && ($s['no_results'] ?? 0) >= 50)->sortByDesc('searches')->first();
        if ($miss) {
            $out[] = ['icon' => '🔎', 'title' => "\"{$miss['label']}\" was searched {$miss['searches']} times", 'text' => "and {$miss['no_results']}% of those searches found nothing."];
        }
        $avg = collect($products)->where('views', '>=', 20)->avg('cart_rate');
        $low = collect($products)->filter(fn ($p) => $p['views'] >= 50 && $p['cart_rate'] !== null && $avg && $p['cart_rate'] < $avg / 2)->sortByDesc('views')->first();
        if ($low) {
            $out[] = ['icon' => '🛒', 'title' => "{$low['label']}: viewed {$low['views']} times,", 'text' => 'added to cart in '.$low['cart_rate'].'% of visits, against '.round($avg, 1).'% for your products.'];
        }
        $k = $kpis['now'];
        $p = $kpis['prev'];
        if ($p['sessions'] >= 50 && $k['sessions'] < 0.7 * $p['sessions']) {
            $out[] = ['icon' => '📉', 'title' => 'Visits are down '.round(100 - 100 * $k['sessions'] / $p['sessions']).'% on the previous period.', 'text' => 'Check Traffic and channels to see which source fell.'];
        }

        return $out;
    }
}
