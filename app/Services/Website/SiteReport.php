<?php

namespace App\Services\Website;

use App\Support\GeoIp;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The numbers behind Internal Admin › Website analytics, built like Google Analytics 4 reports:
 * users (new and returning), sessions, engaged sessions (10 seconds or more, 2 or more pages, or a
 * conversion), engagement time, views, conversions, and the same split by any dimension. Dates are
 * in the report's time zone; every report respects the active filters.
 */
class SiteReport
{
    /** Clicks that count as conversions. */
    public const CONVERSIONS = ['cta_install_clicked', 'contact_submitted'];

    /** Filters a report can take: query key => [column, label]. */
    public const FILTERS = [
        'country' => ['h.country', 'Country'], 'region' => ['h.region', 'Region'], 'city' => ['h.city', 'City'], 'page' => ['h.path', 'Page'],
        'channel' => ['h.channel', 'Channel'], 'source' => ['h.source', 'Source'], 'campaign' => ['h.campaign', 'Campaign'],
        'device' => ['v.device', 'Device'], 'browser' => ['v.browser', 'Browser'], 'os' => ['v.os', 'System'], 'language' => ['v.language', 'Language'],
    ];

    private int $offset;

    /** $people: only visits whose page script answered (real browsers), as Google Analytics counts; false shows every visit. */
    public function __construct(public Carbon $from, public Carbon $to, public array $filters = [], public string $tz = 'UTC', public bool $people = true)
    {
        // Minutes from UTC, for grouping by the report's own days and hours.
        $this->offset = (int) round(now($tz)->utcOffset());
    }

    /** The same length of time just before. */
    public function previous(): self
    {
        $days = $this->from->diffInDays($this->to) + 1;

        return new self($this->from->copy()->subDays((int) round($days)), $this->from->copy()->subSecond(), $this->filters, $this->tz, $this->people);
    }

    /** Page views (or events) in range, with their visitor, and the filters applied. */
    public function hits(string $kind = 'view', ?Carbon $from = null, ?Carbon $to = null): Builder
    {
        $q = DB::table('site_hits as h')->join('site_visitors as v', 'v.id', '=', 'h.site_visitor_id')->where('h.kind', $kind)
            ->whereBetween('h.created_at', [($from ?? $this->from)->copy()->utc(), ($to ?? $this->to)->copy()->utc()])
            ->when($this->people, fn ($q) => $q->where('h.verified', true));
        foreach ($this->filters as $key => $value) {
            if (isset(self::FILTERS[$key]) && $value !== '') {
                $value === '(not set)' ? $q->whereNull(self::FILTERS[$key][0]) : $q->where(self::FILTERS[$key][0], $value);
            }
        }

        return $q;
    }

    /** created_at in the report's time zone, formatted (Y-m-d, H, or weekday 1 = Monday). */
    private function local(string $part): string
    {
        $o = $this->offset;
        if (DB::getDriverName() === 'pgsql') {
            $t = "(h.created_at + interval '{$o} minutes')";

            return match ($part) { 'day' => "to_char({$t}, 'YYYY-MM-DD')", 'hour' => "to_char({$t}, 'HH24')", 'weekday' => "to_char({$t}, 'ID')", 'minute' => "to_char({$t}, 'YYYY-MM-DD HH24:MI')" };
        }
        $t = "h.created_at, '".($o >= 0 ? '+' : '').$o." minutes'";

        return match ($part) { 'day' => "strftime('%Y-%m-%d', {$t})", 'hour' => "strftime('%H', {$t})", 'weekday' => "(((cast(strftime('%w', {$t}) as integer) + 6) % 7) + 1)", 'minute' => "strftime('%Y-%m-%d %H:%M', {$t})" };
    }

    /** The headline numbers. */
    public function totals(): array
    {
        $sessions = $this->hits()->groupBy('h.session_key')->selectRaw('h.session_key, count(*) as views, coalesce(sum(h.duration_ms), 0) as ms')->get();
        $converted = $this->hits('event')->whereIn('h.event', self::CONVERSIONS)->distinct()->pluck('h.session_key')->flip();
        $engaged = $sessions->filter(fn ($s) => $s->views >= 2 || $s->ms >= 10000 || isset($converted[$s->session_key]))->count();
        $users = $this->hits()->distinct()->count('h.site_visitor_id');
        $new = $this->hits()->whereBetween('v.first_seen_at', [$this->from->copy()->utc(), $this->to->copy()->utc()])->distinct()->count('h.site_visitor_id');
        $n = $sessions->count();

        return [
            'users' => $users, 'new' => $new, 'returning' => max(0, $users - $new), 'sessions' => $n, 'views' => (int) $sessions->sum('views'),
            'engaged' => $engaged, 'engagement_rate' => $n ? round($engaged / $n * 100, 1) : 0.0, 'bounce_rate' => $n ? round(100 - $engaged / $n * 100, 1) : 0.0,
            'engagement_time' => $n ? (int) round($sessions->sum('ms') / $n / 1000) : 0,
            'views_per_session' => $n ? round($sessions->sum('views') / $n, 2) : 0.0,
            'conversions' => $this->hits('event')->whereIn('h.event', self::CONVERSIONS)->count(),
            'installs' => $this->hits('event')->where('h.event', 'cta_install_clicked')->count(),
        ];
    }

    /** Users and views per day (per hour for a range of up to two days), with every slot present. */
    public function series(): array
    {
        $hourly = $this->from->diffInHours($this->to) <= 48;
        $key = $hourly ? $this->local('minute') : $this->local('day');
        $rows = $this->hits()->selectRaw(($hourly ? 'substr('.$key.', 1, 13)' : $key).' as k, count(distinct h.site_visitor_id) as users, count(*) as views')->groupByRaw('k')->get()->keyBy('k');
        $out = [];
        for ($t = $this->from->copy()->setTimezone($this->tz); $t->lte($this->to->copy()->setTimezone($this->tz)); $hourly ? $t->addHour() : $t->addDay()) {
            $k = $hourly ? $t->format('Y-m-d H') : $t->format('Y-m-d');
            $out[] = ['label' => $hourly ? $t->format('H:00') : $t->format('j M'), 'users' => (int) ($rows[$k]->users ?? 0), 'views' => (int) ($rows[$k]->views ?? 0)];
        }

        return $out;
    }

    /**
     * Rows for one dimension: name, users, sessions, views and engagement time, biggest first.
     * $column is an SQL column on h (hits) or v (visitors).
     */
    public function dimension(string $column, int $limit = 10, ?Builder $base = null): array
    {
        $rows = ($base ?? $this->hits())->selectRaw("{$column} as name, count(distinct h.site_visitor_id) as users, count(distinct h.session_key) as sessions, count(*) as views, coalesce(avg(h.duration_ms), 0) as ms")
            ->groupByRaw($column)->orderByDesc('users')->orderByDesc('views')->limit($limit)->get();

        return $rows->map(fn ($r) => ['name' => $r->name, 'users' => (int) $r->users, 'sessions' => (int) $r->sessions, 'views' => (int) $r->views, 'seconds' => (int) round($r->ms / 1000)])->all();
    }

    /** Channels with engaged sessions and conversions, as in Google Analytics' traffic acquisition. */
    public function channels(): array
    {
        $rows = $this->dimension('h.channel', 20);
        $sessionsBy = $this->hits()->groupBy('h.session_key')->selectRaw('h.session_key, min(h.channel) as channel, count(*) as views, coalesce(sum(h.duration_ms), 0) as ms')->get();
        $converted = $this->hits('event')->whereIn('h.event', self::CONVERSIONS)->get(['h.session_key', 'h.channel']);
        $done = $converted->pluck('session_key')->flip();
        foreach ($rows as &$r) {
            $mine = $sessionsBy->where('channel', $r['name']);
            $engaged = $mine->filter(fn ($s) => $s->views >= 2 || $s->ms >= 10000 || isset($done[$s->session_key]))->count();
            $r['engagement_rate'] = $mine->count() ? round($engaged / $mine->count() * 100) : 0;
            $r['conversions'] = $converted->where('channel', $r['name'])->count();
        }

        return $rows;
    }

    /** Pages with title, views, users, time, scroll depth, entrances and exits. */
    public function pages(int $limit = 30): array
    {
        $rows = $this->hits()->selectRaw('h.path as name, max(h.title) as title, count(*) as views, count(distinct h.site_visitor_id) as users, coalesce(avg(h.duration_ms), 0) as ms, avg(h.scroll_pct) as scroll, sum(case when h.entry then 1 else 0 end) as entrances')
            ->groupBy('h.path')->orderByDesc('views')->limit($limit)->get();
        // Exits: the last page of each visit.
        $last = $this->hits()->groupBy('h.session_key')->selectRaw('max(h.id) as id');
        $exits = DB::table('site_hits')->whereIn('id', $last)->selectRaw('path, count(*) as n')->groupBy('path')->pluck('n', 'path');

        return $rows->map(fn ($r) => ['name' => $r->name, 'title' => $r->title, 'views' => (int) $r->views, 'users' => (int) $r->users, 'seconds' => (int) round($r->ms / 1000),
            'scroll' => $r->scroll !== null ? (int) round($r->scroll) : null, 'entrances' => (int) $r->entrances, 'exits' => (int) ($exits[$r->name] ?? 0)])->all();
    }

    /** Landing pages: where visits start. */
    public function landing(int $limit = 15): array
    {
        return $this->dimension('h.path', $limit, $this->hits()->where('h.entry', true));
    }

    /** Clicks and other events: name, label, how often and by how many users. */
    public function events(int $limit = 25): array
    {
        return $this->hits('event')->selectRaw('h.event as event, h.label as label, count(*) as n, count(distinct h.site_visitor_id) as users')
            ->groupBy('h.event', 'h.label')->orderByDesc('n')->limit($limit)->get()->map(fn ($r) => (array) $r)->all();
    }

    /** Countries with names and flags. */
    public function countries(int $limit = 25): array
    {
        return array_map(fn ($r) => $r + ['label' => GeoIp::flag($r['name']).' '.GeoIp::countryName($r['name']).($r['name'] ? ' ('.$r['name'].')' : '')], $this->dimension('h.country', $limit));
    }

    /** App installs in range linked to a website visit (or not), with where the visit came from. */
    public function installs(): array
    {
        $rows = DB::table('site_installs as i')->join('stores as s', 's.id', '=', 'i.store_id')
            ->whereBetween('i.installed_at', [$this->from->copy()->utc(), $this->to->copy()->utc()])
            ->orderByDesc('i.installed_at')->get(['i.*', 's.shop_domain', 's.name as store_name']);

        return [
            'total' => $rows->count(), 'linked' => $rows->whereNotNull('site_visitor_id')->count(), 'rows' => $rows->take(50)->values()->all(),
            'by' => fn (string $col) => $rows->whereNotNull('site_visitor_id')->groupBy(fn ($r) => $r->{$col} ?: '(not set)')->map->count()->sortDesc()->all(),
        ];
    }

    /**
     * A funnel: how many visits reached each step, in order, within the visit. A step is a page
     * ("/pricing"), pages starting so ("/blog/*"), any page ("*") or a click ("event:cta_install_clicked").
     */
    public function funnel(array $steps): array
    {
        $steps = array_values(array_filter(array_map('trim', $steps)));
        $match = function (string $step, object $h): bool {
            if (str_starts_with($step, 'event:')) {
                return $h->kind === 'event' && $h->event === substr($step, 6);
            }

            return $h->kind === 'view' && ($step === '*' || (str_ends_with($step, '*') ? str_starts_with($h->path, rtrim($step, '*')) : rtrim($h->path, '/') === rtrim($step, '/')));
        };
        $reached = array_fill(0, count($steps), 0);
        $query = DB::table('site_hits as h')->join('site_visitors as v', 'v.id', '=', 'h.site_visitor_id')
            ->whereBetween('h.created_at', [$this->from->copy()->utc(), $this->to->copy()->utc()])->when($this->people, fn ($q) => $q->where('h.verified', true));
        foreach ($this->filters as $key => $value) {
            if (isset(self::FILTERS[$key]) && $value !== '') {
                $value === '(not set)' ? $query->whereNull(self::FILTERS[$key][0]) : $query->where(self::FILTERS[$key][0], $value);
            }
        }
        $current = null;
        $step = 0;
        $flush = function () use (&$step, &$reached) {
            for ($i = 0; $i < $step; $i++) {
                $reached[$i]++;
            }
        };
        foreach ($query->orderBy('h.session_key')->orderBy('h.created_at')->orderBy('h.id')->limit(200000)->get(['h.session_key', 'h.kind', 'h.path', 'h.event'])->all() as $h) {
            if ($h->session_key !== $current) {
                $flush();
                $current = $h->session_key;
                $step = 0;
            }
            if ($step < count($steps) && $match($steps[$step], $h)) {
                $step++;
            }
        }
        $flush();

        return array_map(fn ($s, $i) => ['step' => $s, 'visits' => $reached[$i], 'of_first' => $reached[0] ? round($reached[$i] / $reached[0] * 100, 1) : 0,
            'from_previous' => $i && $reached[$i - 1] ? round($reached[$i] / $reached[$i - 1] * 100, 1) : 100.0], $steps, array_keys($steps));
    }

    /** Users by weekday (1 = Monday) and hour, in the report's time zone. */
    public function heatmap(): array
    {
        $grid = array_fill(1, 7, array_fill(0, 24, 0));
        foreach ($this->hits()->selectRaw($this->local('weekday').' as d, '.$this->local('hour').' as hr, count(distinct h.site_visitor_id) as users')->groupByRaw('d, hr')->get() as $r) {
            $grid[(int) $r->d][(int) $r->hr] = (int) $r->users;
        }

        return $grid;
    }

    /** The last 30 minutes, minute by minute, whatever the report's range. */
    public static function realtime(string $tz, bool $people = true): array
    {
        $r = new self(now()->subMinutes(30), now(), [], $tz, $people);
        $minutes = $r->hits()->selectRaw($r->local('minute').' as m, count(*) as views')->groupByRaw('m')->pluck('views', 'm');
        $bars = [];
        for ($t = now($tz)->subMinutes(29)->startOfMinute(); $t->lte(now($tz)); $t->addMinute()) {
            $bars[] = ['label' => $t->format('H:i'), 'views' => (int) ($minutes[$t->format('Y-m-d H:i')] ?? 0)];
        }

        return [
            'users' => $r->hits()->distinct()->count('h.site_visitor_id'),
            'users_5' => (new self(now()->subMinutes(5), now(), [], $tz, $people))->hits()->distinct()->count('h.site_visitor_id'),
            'bars' => $bars, 'pages' => $r->dimension('h.path', 10), 'countries' => $r->countries(10), 'channels' => $r->dimension('h.channel', 10),
            'events' => $r->events(10),
        ];
    }
}
