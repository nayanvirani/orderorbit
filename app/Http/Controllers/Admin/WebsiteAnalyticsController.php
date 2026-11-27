<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Internal Admin › Website analytics: who visits the public website, from where, on which pages,
 * for how long, and what they click (App\Services\Website\SiteAnalytics). One visitor's whole
 * history is a click away; opening it is logged, since it shows an IP address.
 */
class WebsiteAnalyticsController extends Controller
{
    public const RANGES = ['today' => 'Today', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days'];

    private function since(string $range): Carbon
    {
        return match ($range) {
            'today' => now()->startOfDay(), '7d' => now()->subDays(6)->startOfDay(), '90d' => now()->subDays(89)->startOfDay(), default => now()->subDays(29)->startOfDay(),
        };
    }

    public function index(Request $request): View
    {
        $range = array_key_exists((string) $request->query('range'), self::RANGES) ? (string) $request->query('range') : '30d';
        $since = $this->since($range);
        $views = fn () => DB::table('site_hits')->where('kind', 'view')->where('created_at', '>=', $since);
        $day = 'substr(cast(created_at as text), 1, 10)';

        $sessions = $views()->distinct()->count('session_key');
        $bounced = DB::query()->fromSub($views()->select('session_key')->groupBy('session_key')->havingRaw('count(*) = 1'), 's')->count();
        $daily = $views()->selectRaw("{$day} as d, count(*) as views, count(distinct site_visitor_id) as visitors")->groupByRaw($day)->orderBy('d')->get()->keyBy('d');
        $days = [];
        for ($d = $since->copy(); $d->lte(now()); $d->addDay()) {
            $k = $d->toDateString();
            $days[$k] = ['views' => (int) ($daily[$k]->views ?? 0), 'visitors' => (int) ($daily[$k]->visitors ?? 0)];
        }
        $visitorIds = $views()->select('site_visitor_id')->distinct();
        $by = fn (string $column) => DB::table('site_visitors')->whereIn('id', $visitorIds)->selectRaw("coalesce({$column}, 'Unknown') as name, count(*) as n")
            ->groupBy($column)->orderByDesc('n')->limit(12)->get();

        return view('admin.website-analytics.index', [
            'range' => $range, 'ranges' => self::RANGES, 'days' => $days,
            'kpis' => [
                'visitors' => $views()->distinct()->count('site_visitor_id'),
                'new' => DB::table('site_visitors')->where('first_seen_at', '>=', $since)->count(),
                'sessions' => $sessions,
                'views' => $views()->count(),
                'time' => (int) round((float) $views()->whereNotNull('duration_ms')->avg('duration_ms') / 1000),
                'bounce' => $sessions ? (int) round($bounced / $sessions * 100) : 0,
                'installs' => DB::table('site_hits')->where('kind', 'event')->where('event', 'cta_install_clicked')->where('created_at', '>=', $since)->count(),
                'live' => DB::table('site_hits')->where('created_at', '>=', now()->subMinutes(5))->distinct()->count('site_visitor_id'),
            ],
            'pages' => $views()->selectRaw('path, count(*) as views, count(distinct site_visitor_id) as visitors, avg(duration_ms) as ms')->groupBy('path')->orderByDesc('views')->limit(25)->get(),
            'sources' => $views()->selectRaw("coalesce(source, 'Direct') as source, coalesce(medium, '') as medium, count(distinct session_key) as sessions")
                ->groupByRaw("coalesce(source, 'Direct'), coalesce(medium, '')")->orderByDesc('sessions')->limit(15)->get(),
            'campaigns' => $views()->whereNotNull('campaign')->selectRaw('campaign, count(distinct session_key) as sessions')->groupBy('campaign')->orderByDesc('sessions')->limit(10)->get(),
            'countries' => $by('country'), 'devices' => $by('device'), 'browsers' => $by('browser'), 'systems' => $by('os'),
            'clicks' => DB::table('site_hits')->where('kind', 'event')->where('created_at', '>=', $since)->selectRaw('event, label, path, count(*) as n')
                ->groupBy('event', 'label', 'path')->orderByDesc('n')->limit(15)->get(),
            'recent' => DB::table('site_visitors')->whereIn('id', $visitorIds)->orderByDesc('last_seen_at')->limit(50)->get(),
            'geo' => is_file(\App\Support\GeoIp::path()),
        ]);
    }

    public function visitor(Request $request, int $visitor): View
    {
        $v = DB::table('site_visitors')->where('id', $visitor)->first() ?? abort(404);
        AuditLog::viewed('website visitor', null, ['site_visitor_id' => $v->id]);

        return view('admin.website-analytics.visitor', [
            'v' => $v,
            'hits' => DB::table('site_hits')->where('site_visitor_id', $v->id)->orderByDesc('created_at')->limit(300)->get(),
            'sessions' => DB::table('site_hits')->where('site_visitor_id', $v->id)->where('kind', 'view')->distinct()->count('session_key'),
        ]);
    }
}
