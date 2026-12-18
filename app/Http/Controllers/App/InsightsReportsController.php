<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\Analytics\Channels;
use App\Services\Analytics\Reports;
use App\Services\Analytics\ShopperJourneys;
use App\Support\Features;
use App\Support\Spa\Page;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Insights (advanced analytics, flag insights_reports): Overview, Realtime, acquisition,
 * engagement, sales and audience reports, Paths and Customer journeys. Every report has the same
 * date range, comparison with the previous period, filters and CSV export.
 */
class InsightsReportsController extends Controller
{
    /** Report columns: key => [label, format]. Formats: int, pct, money, secs, num, text. */
    private const VISIT_COLUMNS = [
        'sessions' => ['Visits', 'int'], 'users' => ['Users', 'int'], 'new_users' => ['New users', 'int'],
        'engagement_rate' => ['Engagement rate', 'pct'], 'engagement_time' => ['Time per user', 'secs'],
        'conversion_rate' => ['Conversion rate', 'pct'], 'orders' => ['Orders', 'int'], 'revenue' => ['Revenue', 'money'],
    ];

    /** The generic table reports: key => [title, description, plan feature, tabs]. */
    private const REPORTS = [
        'traffic' => ['Traffic and channels', 'How shoppers found your store, grouped like Google Analytics.', ['channel' => 'Channel', 'source_medium' => 'Source / medium', 'source' => 'Source', 'medium' => 'Medium']],
        'campaigns' => ['Campaigns', 'Visits from links with UTM tags (utm_campaign).', []],
        'referrals' => ['Referring sites', 'Sites that sent shoppers, other than search engines and social networks.', []],
        'pages' => ['Pages', 'Every page: views, people, visits that started there and how often it was the last page.', []],
        'landing' => ['Landing pages', 'The first page of each visit, and what those visits went on to do.', []],
        'search' => ['Site search', 'What shoppers searched for in your store, and whether they found it.', []],
        'products' => ['Product performance', 'Each product from first view to purchase.', []],
        'sales' => ['Sales', 'Orders and revenue each day.', []],
        'geo' => ['Countries', 'Where your visitors are: the market at checkout, else the country of their time zone.', []],
        'tech' => ['Devices', 'Phones, computers and tablets, browsers, systems and screen sizes.', ['device' => 'Device', 'browser' => 'Browser', 'os' => 'Operating system', 'screen' => 'Screen width']],
        'loyalty' => ['New and returning', 'A returning visitor has visited before.', []],
    ];

    public function overview(Request $request, Store $store): Page
    {
        $r = $this->reports($store, $request);
        $kpis = $r->kpis();
        $channels = $r->byVisit('channel', 10);
        $devices = $r->byVisit('device', 5);
        $searches = $this->locked($store) ? [] : $r->searches(40);
        $products = $this->locked($store) ? [] : $r->products(40);

        return $this->page('insights/overview', $store, $r, 'overview', [
            'kpis' => $kpis,
            'daily' => $r->daily(),
            'channels' => $channels,
            'pages' => array_slice($r->pages(6), 0, 6),
            'countries' => $r->byVisit('country', 8),
            'devices' => $devices,
            'funnel' => $r->checkout(),
            'live' => $r->realtime()['visitors'],
            'findings' => $r->findings($kpis, $channels, $devices, $searches, $products),
            'bots' => $r->bots(),
        ]);
    }

    public function realtime(Request $request, Store $store): Page
    {
        $r = $this->reports($store, $request);

        return $this->page('insights/realtime', $store, $r, 'realtime', ['live' => $r->realtime()]);
    }

    public function report(Request $request, Store $store, string $report): Page|StreamedResponse
    {
        abort_unless(isset(self::REPORTS[$report]), 404);
        [$title, $description, $tabs] = self::REPORTS[$report];
        $r = $this->reports($store, $request);
        $tab = array_key_exists((string) $request->query('tab'), $tabs) ? (string) $request->query('tab') : (array_key_first($tabs) ?? null);
        $locked = $this->locked($store);
        $data = $locked ? ['columns' => [], 'rows' => [], 'totals' => null, 'first' => 'Name'] : $this->build($r, $report, $tab);

        if (! $locked && $request->query('export') === 'csv' && $request->header('X-OO-Download') === '1') {
            return $this->csv($report, $data);
        }

        return $this->page('insights/table', $store, $r, $report, $data + [
            'report' => $report, 'title' => $title, 'description' => $description,
            'tabs' => collect($tabs)->map(fn ($l, $k) => ['key' => $k, 'label' => $l])->values(), 'tab' => $tab,
            'daily' => $locked ? null : $r->daily(),
            'chartMetric' => in_array($report, ['sales', 'products'], true) ? 'revenue' : 'sessions',
        ]);
    }

    public function checkout(Request $request, Store $store): Page
    {
        $r = $this->reports($store, $request);
        $device = array_key_exists((string) $request->query('tab'), Reports::DEVICES) ? (string) $request->query('tab') : null;

        return $this->page('insights/checkout', $store, $r, 'checkout', [
            'steps' => $this->locked($store) ? [] : $r->checkout($device),
            'byDevice' => $this->locked($store) ? [] : collect(Reports::DEVICES)->map(fn ($l, $d) => ['key' => $d, 'label' => $l, 'steps' => $r->checkout($d)])->values(),
            'tab' => $device,
        ]);
    }

    public function retention(Request $request, Store $store): Page
    {
        $r = $this->reports($store, $request);

        return $this->page('insights/retention', $store, $r, 'retention', ['cohorts' => $this->locked($store) ? [] : $r->retention()]);
    }

    public function paths(Request $request, Store $store): Page
    {
        $r = $this->reports($store, $request);
        $left = $request->query('tab') === 'left';

        return $this->page('insights/paths', $store, $r, 'paths', ['paths' => $this->locked($store) ? [] : $r->paths(! $left), 'tab' => $left ? 'left' : 'bought']);
    }

    public function journeys(Request $request, Store $store): Page
    {
        $r = $this->reports($store, $request);
        $locked = ! $store->planIncludes('customer_journeys');
        $j = new ShopperJourneys($r);
        $segment = array_key_exists((string) $request->query('segment'), ShopperJourneys::SEGMENTS) ? (string) $request->query('segment') : 'bought';
        $search = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 60) : null;
        $list = $locked ? null : $j->list($segment, $search, max(1, (int) $request->query('page', 1)));
        if ($list) {
            $names = $this->names($store, collect($list['rows'])->pluck('customer')->filter()->unique()->values()->all());
            $list['rows'] = array_map(fn ($row) => $row + ['name' => $row['customer'] ? ($names[$row['customer']] ?? null) : null], $list['rows']);
        }

        return $this->page('insights/journeys', $store, $r, 'journeys', [
            'locked' => $locked, 'lockedFeature' => 'customer_journeys',
            'summary' => $locked ? null : $j->summary(),
            'routes' => $locked ? [] : $j->routes(),
            'startFinish' => $locked ? [] : $j->startFinish(),
            'segments' => $locked ? [] : $j->segmentCounts(),
            'segment' => $segment, 'q' => $search, 'list' => $list, 'channels' => Channels::ALL,
        ]);
    }

    public function journey(Request $request, Store $store, string $visitor): Page
    {
        abort_unless($store->planIncludes('customer_journeys'), 404);
        $r = $this->reports($store, $request);
        $journey = (new ShopperJourneys($r))->show($visitor);
        abort_if($journey === null, 404);
        $journey['name'] = $journey['customer'] ? ($this->names($store, [$journey['customer']])[$journey['customer']] ?? null) : null;

        return $this->page('insights/journey', $store, $r, 'journeys', [
            'journey' => $journey,
            'experiences' => AnalyticsReportsController::experienceMap($store),
        ]);
    }

    // ------------------------------------------------------------------

    private function reports(Store $store, Request $request): Reports
    {
        abort_unless(Features::enabled('insights_reports', $store), 404);

        return Reports::fromRequest($store, $request);
    }

    private function locked(Store $store): bool
    {
        return ! $store->planIncludes('advanced_analytics');
    }

    private function page(string $component, Store $store, Reports $r, string $current, array $props): Page
    {
        $freshest = \Illuminate\Support\Facades\DB::table('analytics_events')->where('store_id', $store->id)->max('occurred_at');

        return page($component, [
            'period' => $r->describe(), 'current' => $current,
            'locked' => $current === 'overview' || $current === 'realtime' ? false : $this->locked($store), 'lockedFeature' => 'advanced_analytics',
            'currency' => $store->currency ?? 'USD', 'freshest' => $freshest ? \Illuminate\Support\Carbon::parse($freshest, 'UTC')->toIso8601String() : null,
            'docsUrl' => route('site.docs', 'analytics'),
            'filterOptions' => $this->filterOptions($store),
            'channelColors' => Channels::ALL,
        ] + $props);
    }

    /** Values to pick from for each filter (what's been recorded in the last 90 days). */
    private function filterOptions(Store $store): array
    {
        return Cache::remember("insights:filters:{$store->id}", 600, function () use ($store) {
            $q = fn () => \Illuminate\Support\Facades\DB::table('analytics_sessions')->where('store_id', $store->id)->where('started_at', '>=', now()->subDays(90));
            $top = fn (string $col) => $q()->whereNotNull($col)->selectRaw("{$col} as v, count(*) as n")->groupBy($col)->orderByDesc('n')->limit(40)->pluck('v')->all();

            return [
                'device' => collect(Reports::DEVICES)->map(fn ($l, $k) => ['value' => $k, 'label' => $l])->values()->all(),
                'country' => collect($top('country'))->map(fn ($c) => ['value' => $c, 'label' => Reports::countryName($c)])->sortBy('label')->values()->all(),
                'channel' => collect(Channels::ALL)->keys()->map(fn ($c) => ['value' => $c, 'label' => $c])->all(),
                'source' => collect($top('source'))->map(fn ($s) => ['value' => $s, 'label' => $s])->all(),
                'campaign' => collect($top('campaign'))->map(fn ($s) => ['value' => $s, 'label' => $s])->all(),
            ];
        });
    }

    /** A table report's columns, rows and totals. */
    private function build(Reports $r, string $report, ?string $tab): array
    {
        $visit = fn (string $dim, string $first, ?callable $scope = null, int $limit = 100) => [
            'first' => $first, 'columns' => self::columns(self::VISIT_COLUMNS),
            'rows' => $r->byVisit($dim, $limit, $scope), 'totals' => $r->totals($scope),
        ];

        return match ($report) {
            'traffic' => $visit($tab ?? 'channel', self::REPORTS['traffic'][2][$tab ?? 'channel']) + ['colors' => ($tab ?? 'channel') === 'channel' ? Channels::ALL : null],
            'campaigns' => $visit('campaign', 'Campaign', fn ($q) => $q->whereNotNull('campaign')),
            'referrals' => $visit('source', 'Site', fn ($q) => $q->whereIn('channel', ['Referral', 'AI assistants'])),
            'landing' => $visit('landing', 'Landing page'),
            'geo' => $visit('country', 'Country', null, 250),
            'tech' => $visit($tab ?? 'device', self::REPORTS['tech'][2][$tab ?? 'device']),
            'loyalty' => $visit('visitor', 'Visitors'),
            'pages' => ['first' => 'Page', 'columns' => self::columns(['views' => ['Views', 'int'], 'users' => ['Users', 'int'], 'entrances' => ['Visits started here', 'int'], 'exit_rate' => ['Exit rate', 'pct']]),
                'rows' => $r->pages(200), 'totals' => null],
            'search' => ['first' => 'Search term', 'columns' => self::columns(['searches' => ['Searches', 'int'], 'users' => ['People', 'int'], 'no_results' => ['No results', 'pct'], 'ordered' => ['Visits that ordered', 'int']]),
                'rows' => $r->searches(200), 'totals' => null],
            'products' => ['first' => 'Product', 'columns' => self::columns(['views' => ['Views', 'int'], 'cart_rate' => ['Added to cart', 'pct'], 'orders' => ['Orders', 'int'], 'quantity' => ['Units', 'int'], 'buy_rate' => ['Bought', 'pct'], 'revenue' => ['Revenue', 'money']]),
                'rows' => $r->products(200), 'totals' => null],
            'sales' => ['first' => 'Day', 'columns' => self::columns(['orders' => ['Orders', 'int'], 'revenue' => ['Revenue', 'money'], 'aov' => ['Average order', 'money']]),
                'rows' => $r->sales(), 'totals' => null],
            default => ['first' => 'Name', 'columns' => [], 'rows' => [], 'totals' => null],
        };
    }

    private static function columns(array $cols): array
    {
        return collect($cols)->map(fn ($c, $k) => ['key' => $k, 'label' => $c[0], 'format' => $c[1]])->values()->all();
    }

    private function csv(string $report, array $data): StreamedResponse
    {
        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_merge([$data['first']], array_column($data['columns'], 'label')));
            foreach ($data['rows'] as $row) {
                fputcsv($out, array_merge([$row['label'] ?? $row['key'] ?? ''], array_map(fn ($c) => $row[$c['key']] ?? '', $data['columns'])));
            }
            fclose($out);
        }, "growvia-{$report}-".now()->toDateString().'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Customer names, read from Shopify when the page opens (Growvia keeps only the customer
     * number). Empty when the store's access doesn't include customer names.
     */
    private function names(Store $store, array $ids): array
    {
        $ids = array_slice(array_values(array_filter($ids, fn ($id) => preg_match('/^\d{1,20}$/', (string) $id))), 0, 50);
        if (! $ids) {
            return [];
        }
        $key = "insights:names:{$store->id}:".md5(implode(',', $ids));

        return Cache::remember($key, 600, function () use ($store, $ids) {
            try {
                $data = app(\App\Services\Shopify\AdminApi::class)->graphql($store, 'query ($ids: [ID!]!) { nodes(ids: $ids) { ... on Customer { id displayName } } }',
                    ['ids' => array_map(fn ($id) => 'gid://shopify/Customer/'.$id, $ids)]);
            } catch (\Throwable) {
                return [];
            }

            return collect($data['nodes'] ?? [])->filter(fn ($n) => is_array($n) && ! empty($n['displayName']))
                ->mapWithKeys(fn ($n) => [preg_replace('/\D/', '', (string) $n['id']) => (string) $n['displayName']])->all();
        });
    }
}
