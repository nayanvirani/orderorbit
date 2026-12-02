<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\Website\SiteAnalytics;
use App\Services\Website\SiteReport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Internal Admin › Website analytics, laid out like Google Analytics: Overview, Realtime,
 * Acquisition, Engagement, Audience (location, technology, new and returning) and Visitors, for
 * any date range compared with the period before, filtered by clicking any value. One visitor's
 * whole history is a click away; opening it is logged, since it shows an IP address.
 */
class WebsiteAnalyticsController extends Controller
{
    public const RANGES = ['today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '28d' => 'Last 28 days', '90d' => 'Last 90 days', '12m' => 'Last 12 months'];

    public const TABS = ['overview' => 'Overview', 'realtime' => 'Realtime', 'acquisition' => 'Acquisition', 'engagement' => 'Engagement', 'funnels' => 'Funnels', 'audience' => 'Audience', 'visitors' => 'Visitors', 'settings' => 'Settings'];

    /** Reports that download as CSV: key => [title, how to build it]. */
    private function exports(SiteReport $r): array
    {
        return [
            'channels' => ['Channels', fn () => $r->channels()], 'sources' => ['Source and medium', fn () => $r->dimension("coalesce(h.source, '(direct)') || ' / ' || coalesce(h.medium, '(none)')", 10000)],
            'campaigns' => ['Campaigns', fn () => $r->dimension('h.campaign', 10000, $r->hits()->whereNotNull('h.campaign'))],
            'referrers' => ['Referring pages', fn () => $r->dimension('h.referrer', 10000, $r->hits()->whereNotNull('h.referrer'))],
            'landing' => ['Landing pages', fn () => $r->landing(10000)], 'pages' => ['Pages', fn () => $r->pages(10000)],
            'countries' => ['Countries', fn () => array_map(fn ($x) => ['name' => $x['label']] + $x, $r->countries(10000))],
            'regions' => ['Regions', fn () => $r->dimension("coalesce(h.region, '') || ', ' || coalesce(h.country, '')", 10000)],
            'cities' => ['Cities', fn () => $r->dimension("coalesce(h.city, '') || ', ' || coalesce(h.country, '')", 10000)],
            'devices' => ['Devices', fn () => $r->dimension('v.device', 10000)], 'browsers' => ['Browsers', fn () => $r->dimension("v.browser || coalesce(' ' || v.browser_version, '')", 10000)],
            'systems' => ['Operating systems', fn () => $r->dimension("v.os || coalesce(' ' || v.os_version, '')", 10000)], 'screens' => ['Screens', fn () => $r->dimension('v.screen', 10000)],
            'languages' => ['Languages', fn () => $r->dimension('v.language', 10000)], 'events' => ['Events', fn () => $r->events(10000)],
            'visitors' => ['Visitors', fn () => DB::table('site_visitors')->whereIn('id', $r->hits()->select('h.site_visitor_id')->distinct())->orderByDesc('last_seen_at')->limit(50000)
                ->get(['id', 'name', 'email', 'store_url', 'country', 'region', 'city', 'ip', 'device', 'browser', 'browser_version', 'os', 'os_version', 'screen', 'language', 'timezone',
                    'first_channel', 'first_source', 'first_landing', 'visits', 'pageviews', 'first_seen_at', 'last_seen_at'])->map(fn ($v) => (array) $v)->all()],
        ];
    }

    /** [from, to, label] in the report's time zone. */
    private function period(Request $request, string $tz): array
    {
        $now = now($tz);
        $custom = $request->filled('from') && $request->filled('to');
        if ($custom) {
            try {
                $from = Carbon::parse((string) $request->query('from'), $tz)->startOfDay();
                $to = Carbon::parse((string) $request->query('to'), $tz)->endOfDay();
                if ($from->lte($to) && $from->diffInDays($to) <= 400) {
                    return [$from, $to->min($now), $from->format('j M Y').' – '.$to->format('j M Y'), 'custom'];
                }
            } catch (\Throwable) {
                // fall back to the default range
            }
        }
        $range = array_key_exists((string) $request->query('range'), self::RANGES) ? (string) $request->query('range') : '28d';
        [$from, $to] = match ($range) {
            'today' => [$now->copy()->startOfDay(), $now],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            '7d' => [$now->copy()->subDays(6)->startOfDay(), $now],
            '90d' => [$now->copy()->subDays(89)->startOfDay(), $now],
            '12m' => [$now->copy()->subMonths(12)->addDay()->startOfDay(), $now],
            default => [$now->copy()->subDays(27)->startOfDay(), $now],
        };

        return [$from, $to, self::RANGES[$range], $range];
    }

    public function index(Request $request): View
    {
        $settings = SiteAnalytics::settings();
        $tz = $settings['timezone'];
        [$from, $to, $label, $range] = $this->period($request, $tz);
        $filters = array_filter(array_intersect_key((array) $request->query('f', []), SiteReport::FILTERS), fn ($v) => is_string($v) && $v !== '');
        // Real browsers only (as Google Analytics counts), unless "all visits" is asked for.
        $report = new SiteReport($from, $to, $filters, $tz, ! $request->boolean('all'));
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'overview';

        $data = ['tab' => $tab, 'tabs' => self::TABS, 'range' => $range, 'ranges' => self::RANGES, 'label' => $label, 'from' => $from, 'to' => $to,
            'filters' => $filters, 'filterNames' => SiteReport::FILTERS, 'settings' => $settings, 'geo' => \App\Support\GeoIp::ready(), 'tz' => $tz, 'people' => $report->people];

        $data += match ($tab) {
            'realtime' => ['live' => SiteReport::realtime($tz, $report->people)],
            'funnels' => ['funnels' => collect($settings['funnels'])->map(fn ($steps) => $report->funnel($steps))->all()],
            'acquisition' => ['channels' => $report->channels(), 'sources' => $report->dimension("coalesce(h.source, '(direct)') || ' / ' || coalesce(h.medium, '(none)')", 25),
                'campaigns' => $report->dimension('h.campaign', 15, $report->hits()->whereNotNull('h.campaign')), 'referrers' => $report->dimension('h.referrer', 20, $report->hits()->whereNotNull('h.referrer')),
                'landing' => $report->landing(15), 'installs' => $report->installs()],
            'engagement' => ['pages' => $report->pages(40), 'landing' => $report->landing(15), 'events' => $report->events(30), 'totals' => $report->totals()],
            'audience' => ['totals' => $report->totals(), 'countries' => $report->countries(30), 'regions' => $report->dimension("coalesce(h.region, '') || '|' || coalesce(h.country, '')", 20),
                'cities' => $report->dimension("coalesce(h.city, '') || '|' || coalesce(h.country, '')", 25), 'devices' => $report->dimension('v.device'),
                'browsers' => $report->dimension("v.browser || coalesce(' ' || v.browser_version, '')", 15), 'systems' => $report->dimension("v.os || coalesce(' ' || v.os_version, '')", 15),
                'screens' => $report->dimension('v.screen', 12), 'languages' => $report->dimension('v.language', 12), 'timezones' => $report->dimension('v.timezone', 12), 'heatmap' => $report->heatmap()],
            'visitors' => ['visitors' => $this->visitors($request, $report)],
            'settings' => [],
            default => ['totals' => $report->totals(), 'before' => $report->previous()->totals(), 'series' => $report->series(), 'previousSeries' => $report->previous()->series(),
                'channels' => $report->channels(), 'pages' => $report->pages(10), 'countries' => $report->countries(10), 'devices' => $report->dimension('v.device'),
                'events' => $report->events(8), 'realtimeUsers' => SiteReport::realtime($tz, $report->people)['users'], 'installs' => $report->installs()],
        };

        return view('admin.website-analytics.index', $data);
    }

    /** Visitors seen in the range, newest first, searchable by name, email, IP, country or city. */
    private function visitors(Request $request, SiteReport $report)
    {
        $ids = $report->hits()->select('h.site_visitor_id')->distinct();
        $q = trim((string) $request->query('q'));

        return DB::table('site_visitors')->whereIn('id', $ids)
            // Any case: lower() on both sides (PostgreSQL's like is case-sensitive).
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->whereRaw('lower(email) like ?', ['%'.mb_strtolower($q).'%'])->orWhereRaw('lower(name) like ?', ['%'.mb_strtolower($q).'%'])
                ->orWhere('ip', 'like', $q.'%')->orWhereRaw('lower(city) like ?', ['%'.mb_strtolower($q).'%'])->orWhere('country', strtoupper($q))->orWhereRaw('lower(store_url) like ?', ['%'.mb_strtolower($q).'%'])))
            ->orderByDesc('last_seen_at')->paginate(50)->withQueryString();
    }

    public function visitor(Request $request, int $visitor): View
    {
        $v = DB::table('site_visitors')->where('id', $visitor)->first() ?? abort(404);
        AuditLog::viewed('website visitor', null, ['site_visitor_id' => $v->id]);
        $hits = DB::table('site_hits')->where('site_visitor_id', $v->id)->orderByDesc('created_at')->limit(500)->get();

        return view('admin.website-analytics.visitor', [
            'v' => $v, 'installs' => DB::table('site_installs as i')->join('stores as s', 's.id', '=', 'i.store_id')->where('i.site_visitor_id', $v->id)->get(['i.*', 's.shop_domain']), 'tz' => SiteAnalytics::settings()['timezone'],
            'sessions' => $hits->where('kind', 'view')->groupBy('session_key'),
            'hits' => $hits,
        ]);
    }

    /** One report as CSV, for the same dates and filters as the page. */
    public function export(Request $request)
    {
        $settings = SiteAnalytics::settings();
        [$from, $to] = $this->period($request, $settings['timezone']);
        $filters = array_filter(array_intersect_key((array) $request->query('f', []), SiteReport::FILTERS), fn ($v) => is_string($v) && $v !== '');
        $exports = $this->exports(new SiteReport($from, $to, $filters, $settings['timezone'], ! $request->boolean('all')));
        [$title, $build] = $exports[(string) $request->query('report')] ?? abort(404);
        $rows = $build();
        AuditLog::record('admin.site_analytics_export', null, ['by' => $request->user()->email, 'report' => $request->query('report')]);
        $name = 'growvia-website-'.\Illuminate\Support\Str::slug($title).'-'.$from->format('Ymd').'-'.$to->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            if ($rows) {
                fputcsv($out, array_keys((array) reset($rows)));
            }
            foreach ($rows as $row) {
                // A value starting with = + - @ would run as a formula in a spreadsheet.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v, array_values((array) $row)));
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate(['consent' => ['required', 'in:everywhere,eu,off'], 'timezone' => ['required', 'timezone:all'], 'exclude_ips' => ['nullable', 'string', 'max:3000'],
            'weekly_to' => ['nullable', 'string', 'max:1000'], 'funnels' => ['nullable', 'string', 'max:4000']]);
        $ips = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['exclude_ips'] ?? ''))), fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP)));
        $to = array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) ($data['weekly_to'] ?? ''))), fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        // One funnel per line: "Name: step > step > step".
        $funnels = [];
        foreach (preg_split('/\R/', (string) ($data['funnels'] ?? '')) as $line) {
            if (str_contains($line, ':') && str_contains($line, '>')) {
                [$name, $steps] = explode(':', $line, 2);
                $steps = array_values(array_filter(array_map('trim', explode('>', $steps))));
                if (trim($name) !== '' && count($steps) >= 2) {
                    $funnels[mb_substr(trim($name), 0, 60)] = array_slice(array_map(fn ($s) => mb_substr($s, 0, 120), $steps), 0, 8);
                }
            }
        }
        SiteAnalytics::saveSettings(['consent' => $data['consent'], 'timezone' => $data['timezone'], 'exclude_ips' => array_slice($ips, 0, 100),
            'weekly_email' => $request->boolean('weekly_email'), 'weekly_to' => array_slice($to, 0, 10), 'funnels' => $funnels ?: SiteAnalytics::DEFAULT_FUNNELS]);
        AuditLog::record('admin.site_analytics_settings', null, ['by' => $request->user()->email, 'consent' => $data['consent']]);

        return redirect()->route('admin.site-analytics', ['tab' => 'settings'])->with('status', 'Website analytics settings saved.');
    }
}
