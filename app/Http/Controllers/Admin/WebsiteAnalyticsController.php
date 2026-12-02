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

    public const TABS = ['overview' => 'Overview', 'realtime' => 'Realtime', 'acquisition' => 'Acquisition', 'engagement' => 'Engagement', 'audience' => 'Audience', 'visitors' => 'Visitors', 'settings' => 'Settings'];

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
        $report = new SiteReport($from, $to, $filters, $tz);
        $tab = array_key_exists((string) $request->query('tab'), self::TABS) ? (string) $request->query('tab') : 'overview';

        $data = ['tab' => $tab, 'tabs' => self::TABS, 'range' => $range, 'ranges' => self::RANGES, 'label' => $label, 'from' => $from, 'to' => $to,
            'filters' => $filters, 'filterNames' => SiteReport::FILTERS, 'settings' => $settings, 'geo' => \App\Support\GeoIp::ready(), 'tz' => $tz];

        $data += match ($tab) {
            'realtime' => ['live' => SiteReport::realtime($tz)],
            'acquisition' => ['channels' => $report->channels(), 'sources' => $report->dimension("coalesce(h.source, '(direct)') || ' / ' || coalesce(h.medium, '(none)')", 25),
                'campaigns' => $report->dimension('h.campaign', 15, $report->hits()->whereNotNull('h.campaign')), 'referrers' => $report->dimension('h.referrer', 20, $report->hits()->whereNotNull('h.referrer')),
                'landing' => $report->landing(15)],
            'engagement' => ['pages' => $report->pages(40), 'landing' => $report->landing(15), 'events' => $report->events(30), 'totals' => $report->totals()],
            'audience' => ['totals' => $report->totals(), 'countries' => $report->countries(30), 'regions' => $report->dimension("coalesce(h.region, '') || '|' || coalesce(h.country, '')", 20),
                'cities' => $report->dimension("coalesce(h.city, '') || '|' || coalesce(h.country, '')", 25), 'devices' => $report->dimension('v.device'),
                'browsers' => $report->dimension("v.browser || coalesce(' ' || v.browser_version, '')", 15), 'systems' => $report->dimension("v.os || coalesce(' ' || v.os_version, '')", 15),
                'screens' => $report->dimension('v.screen', 12), 'languages' => $report->dimension('v.language', 12), 'timezones' => $report->dimension('v.timezone', 12), 'heatmap' => $report->heatmap()],
            'visitors' => ['visitors' => $this->visitors($request, $report)],
            'settings' => [],
            default => ['totals' => $report->totals(), 'before' => $report->previous()->totals(), 'series' => $report->series(), 'previousSeries' => $report->previous()->series(),
                'channels' => $report->channels(), 'pages' => $report->pages(10), 'countries' => $report->countries(10), 'devices' => $report->dimension('v.device'),
                'events' => $report->events(8), 'realtimeUsers' => SiteReport::realtime($tz)['users']],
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
            'v' => $v, 'tz' => SiteAnalytics::settings()['timezone'],
            'sessions' => $hits->where('kind', 'view')->groupBy('session_key'),
            'hits' => $hits,
        ]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate(['consent' => ['required', 'in:everywhere,eu,off'], 'timezone' => ['required', 'timezone:all'], 'exclude_ips' => ['nullable', 'string', 'max:3000']]);
        $ips = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($data['exclude_ips'] ?? ''))), fn ($ip) => filter_var($ip, FILTER_VALIDATE_IP)));
        SiteAnalytics::saveSettings(['consent' => $data['consent'], 'timezone' => $data['timezone'], 'exclude_ips' => array_slice($ips, 0, 100)]);
        AuditLog::record('admin.site_analytics_settings', null, ['by' => $request->user()->email, 'consent' => $data['consent']]);

        return redirect()->route('admin.site-analytics', ['tab' => 'settings'])->with('status', 'Website analytics settings saved.');
    }
}
