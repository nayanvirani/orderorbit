@extends('admin.layout')
@section('title', 'Website analytics')
@section('content')
@php
    use App\Support\GeoIp;
    $keep = array_filter(['range' => request('from') ? null : $range, 'from' => request('from'), 'to' => request('to'), 'f' => $filters ?: null]);
    $url = fn (array $over = []) => route('admin.site-analytics', array_filter(array_replace($keep, ['tab' => $tab], $over), fn ($v) => $v !== null && $v !== []));
    // Click any value to filter the whole report by it.
    $filterUrl = fn (string $key, $value) => $url(['f' => array_replace($filters, [$key => $value === null || $value === '' ? '(not set)' : (string) $value])]);
    $time = fn ($s) => $s >= 3600 ? floor($s / 3600).'h '.floor(($s % 3600) / 60).'m' : ($s >= 60 ? floor($s / 60).'m '.str_pad($s % 60, 2, '0', STR_PAD_LEFT).'s' : $s.'s');
    $n = fn ($v) => is_float($v) ? rtrim(rtrim(number_format($v, 2), '0'), '.') : number_format((int) $v);
    $delta = function ($now, $before, bool $lowerIsBetter = false) {
        if (! $before) {
            return $now ? '<span class="wa-delta">new</span>' : '';
        }
        $pct = round(($now - $before) / $before * 100, 1);
        $good = $lowerIsBetter ? $pct < 0 : $pct > 0;

        return '<span class="wa-delta '.($pct == 0 ? '' : ($good ? 'up' : 'down')).'">'.($pct > 0 ? '↑' : ($pct < 0 ? '↓' : '')).' '.abs($pct).'%</span>';
    };
    $place = fn (string $v) => (function ($parts) { [$name, $cc] = array_pad($parts, 2, ''); return ($name !== '' ? $name : '(not set)').($cc ? ', '.GeoIp::countryName($cc) : ''); })(explode('|', (string) $v, 2));
@endphp
<style>
    .wa-tabs{display:flex;flex-wrap:wrap;gap:2px;border-bottom:1px solid var(--line);margin:0 0 16px}
    .wa-tabs a{padding:10px 14px;margin-bottom:-1px;border-bottom:2px solid transparent;color:var(--muted);font-weight:600;text-decoration:none}
    .wa-tabs a[aria-current]{color:var(--ink);border-color:#5b45f0}
    .wa-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 14px}
    .wa-bar form{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
    .wa-bar input[type=date]{padding:6px 8px;border:1px solid var(--line);border-radius:8px}
    .wa-chip{display:inline-flex;gap:6px;align-items:center;padding:5px 10px;border-radius:999px;background:#ece8ff;color:#3b2bb8;font-size:13px;font-weight:600;text-decoration:none}
    .wa-kpis{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px;margin:0 0 16px}
    .wa-kpis>div{border:1px solid var(--line);border-radius:12px;background:var(--surface);padding:14px 16px;display:grid;gap:2px}
    .wa-kpis small{color:var(--muted);font-weight:600;font-size:12.5px}.wa-kpis b{font-size:26px;font-variant-numeric:tabular-nums}
    .wa-kpis span{font-size:12px;color:var(--muted)}
    .wa-delta{font-size:12px;font-weight:700;color:var(--muted)}.wa-delta.up{color:#0c7a43}.wa-delta.down{color:#b4232c}
    .wa-table td a.wa-f{color:inherit;text-decoration:none;border-bottom:1px dotted #9a92d6}.wa-table td a.wa-f:hover{color:#5b45f0}
    .wa-table td.num,.wa-table th.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
    .wa-pct{display:block;height:4px;border-radius:2px;background:#ecebf3;margin-top:4px;overflow:hidden}.wa-pct i{display:block;height:100%;background:#5b45f0}
    .wa-chart{width:100%;height:auto;display:block}
    .wa-heat{display:grid;grid-template-columns:40px repeat(24,1fr);gap:2px;font-size:11px;color:var(--muted)}
    .wa-heat i{display:block;height:18px;border-radius:3px;background:#5b45f0}
    .wa-live{font-size:13px;font-weight:600;color:#0c7a43}.wa-live:before{content:"";display:inline-block;width:8px;height:8px;border-radius:50%;background:#0c7a43;margin-right:6px}
    .wa-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:16px}
    @media (max-width:700px){.wa-grid{grid-template-columns:1fr}}
</style>

<div class="ad-head">
    <div><h1>Website analytics</h1><p>growvia.orderorbit.space · {{ $label }} · times in {{ $tz }}. Crawlers, the Growvia team and excluded IPs aren't counted.</p></div>
    @if ($tab !== 'realtime')<div class="ad-actions"><a class="wa-live" href="{{ $url(['tab' => 'realtime']) }}">{{ isset($realtimeUsers) ? $realtimeUsers.' '.\Illuminate\Support\Str::plural('user', $realtimeUsers).' in the last 30 minutes' : 'Realtime' }}</a></div>@endif
</div>
@unless ($geo)<div class="ad-note">The location database is downloading; countries and cities show as "(not set)" until it's ready (a few minutes after a deploy).</div>@endunless

<nav class="wa-tabs" aria-label="Reports">@foreach ($tabs as $k => $t)<a href="{{ $url(['tab' => $k]) }}" @if ($tab === $k) aria-current="page" @endif>{{ $t }}</a>@endforeach</nav>

@if (! in_array($tab, ['realtime', 'settings'], true))
<div class="wa-bar">
    @foreach ($ranges as $k => $r)<a class="ad-btn {{ $range === $k ? 'primary' : '' }}" href="{{ route('admin.site-analytics', array_filter(['tab' => $tab, 'range' => $k, 'f' => $filters ?: null])) }}">{{ $r }}</a>@endforeach
    <form method="GET" action="{{ route('admin.site-analytics') }}">
        <input type="hidden" name="tab" value="{{ $tab }}">@foreach ($filters as $k => $v)<input type="hidden" name="f[{{ $k }}]" value="{{ $v }}">@endforeach
        <input type="date" name="from" value="{{ $from->format('Y-m-d') }}" aria-label="From"> – <input type="date" name="to" value="{{ $to->format('Y-m-d') }}" aria-label="To">
        <button class="ad-btn {{ $range === 'custom' ? 'primary' : '' }}">Apply</button>
    </form>
</div>
@if ($filters)
    <div class="wa-bar">
        <span class="ad-muted">Filtered by</span>
        @foreach ($filters as $k => $v)
            <a class="wa-chip" href="{{ $url(['f' => array_diff_key($filters, [$k => 1]) ?: null]) }}" title="Remove this filter">{{ $filterNames[$k][1] }}: {{ $k === 'country' ? GeoIp::countryName($v) : $v }} ✕</a>
        @endforeach
        <a class="ad-btn" href="{{ $url(['f' => null]) }}">Clear all</a>
    </div>
@endif
@endif

{{-- ================= OVERVIEW ================= --}}
@if ($tab === 'overview')
    <div class="wa-kpis">
        @foreach ([['Users', 'users', false], ['New users', 'new', false], ['Sessions', 'sessions', false], ['Engaged sessions', 'engaged', false], ['Views', 'views', false], ['Conversions', 'conversions', false]] as [$title, $k, $inv])
            <div><small>{{ $title }}</small><b>{{ $n($totals[$k]) }}</b><span>{!! $delta($totals[$k], $before[$k], $inv) !!} vs previous period ({{ $n($before[$k]) }})</span></div>
        @endforeach
        <div><small>Engagement rate</small><b>{{ $totals['engagement_rate'] }}%</b><span>{!! $delta($totals['engagement_rate'], $before['engagement_rate']) !!} · bounce {{ $totals['bounce_rate'] }}%</span></div>
        <div><small>Avg. engagement time</small><b>{{ $time($totals['engagement_time']) }}</b><span>{!! $delta($totals['engagement_time'], $before['engagement_time']) !!} per session</span></div>
        <div><small>Views per session</small><b>{{ $totals['views_per_session'] }}</b><span>{!! $delta($totals['views_per_session'], $before['views_per_session']) !!}</span></div>
        <div><small>Returning users</small><b>{{ $n($totals['returning']) }}</b><span>Recognised with the cookie</span></div>
    </div>

    @php
        $max = max(1, max(array_column($series, 'users') ?: [0]), max(array_column($previousSeries, 'users') ?: [0]));
        $w = 1000; $h = 220; $cnt = max(2, count($series));
        $line = fn ($s) => implode(' ', array_map(fn ($p, $i) => round($i / ($cnt - 1) * $w, 1).','.round($h - $p['users'] / $max * ($h - 20), 1), $s, array_keys($s)));
    @endphp
    <section class="ad-card">
        <h2>Users over time <span class="ad-muted" style="font-weight:400;font-size:13px">— solid: {{ $label }} · dashed: previous period</span></h2>
        <svg class="wa-chart" viewBox="0 -10 {{ $w }} {{ $h + 30 }}" role="img" aria-label="Users over time">
            @foreach ([0, .5, 1] as $g)<line x1="0" x2="{{ $w }}" y1="{{ $h - $g * ($h - 20) }}" y2="{{ $h - $g * ($h - 20) }}" stroke="#ecebf3"/><text x="0" y="{{ $h - $g * ($h - 20) - 4 }}" font-size="12" fill="#8a87a3">{{ round($max * $g) }}</text>@endforeach
            <polyline points="{{ $line(array_slice($previousSeries, 0, $cnt)) }}" fill="none" stroke="#b8b0f2" stroke-width="2" stroke-dasharray="6 5"/>
            <polyline points="{{ $line($series) }}" fill="none" stroke="#5b45f0" stroke-width="3" stroke-linejoin="round"/>
            @foreach ($series as $i => $p)<circle cx="{{ round($i / ($cnt - 1) * $w, 1) }}" cy="{{ round($h - $p['users'] / $max * ($h - 20), 1) }}" r="3.5" fill="#5b45f0"><title>{{ $p['label'] }}: {{ $p['users'] }} users, {{ $p['views'] }} views</title></circle>@endforeach
            @foreach ($series as $i => $p)@if ($i % max(1, intdiv($cnt, 8)) === 0 || $i === $cnt - 1)<text x="{{ min($w - 30, round($i / ($cnt - 1) * $w)) }}" y="{{ $h + 18 }}" font-size="12" fill="#8a87a3">{{ $p['label'] }}</text>@endif @endforeach
        </svg>
    </section>

    <div class="wa-grid">
        @include('admin.website-analytics.table', ['title' => 'Traffic by channel', 'key' => 'channel', 'rows' => $channels, 'extra' => ['engagement_rate' => 'Engaged %', 'conversions' => 'Conversions']])
        @include('admin.website-analytics.table', ['title' => 'Countries', 'key' => 'country', 'rows' => $countries])
        @include('admin.website-analytics.pages', ['title' => 'Top pages', 'rows' => $pages])
        @include('admin.website-analytics.table', ['title' => 'Devices', 'key' => 'device', 'rows' => $devices])
    </div>
    @include('admin.website-analytics.events', ['rows' => $events])
@endif

{{-- ================= REALTIME ================= --}}
@if ($tab === 'realtime')
    <meta http-equiv="refresh" content="30">
    <div class="wa-kpis">
        <div><small>Users in the last 30 minutes</small><b>{{ $live['users'] }}</b><span class="wa-live">{{ $live['users_5'] }} in the last 5 minutes</span></div>
    </div>
    @php($lmax = max(1, max(array_column($live['bars'], 'views'))))
    <section class="ad-card">
        <h2>Views per minute</h2>
        <div style="display:flex;align-items:flex-end;gap:3px;height:120px">@foreach ($live['bars'] as $b)<div title="{{ $b['label'] }}: {{ $b['views'] }} views" style="flex:1;background:#5b45f0;border-radius:3px 3px 0 0;height:{{ max(2, round($b['views'] / $lmax * 100)) }}%;opacity:{{ $b['views'] ? 1 : .15 }}"></div>@endforeach</div>
        <div class="ad-muted" style="display:flex;justify-content:space-between;font-size:12px;margin-top:6px"><span>30 minutes ago</span><span>Now · refreshes every 30 seconds</span></div>
    </section>
    <div class="wa-grid">
        @include('admin.website-analytics.table', ['title' => 'Pages now', 'key' => 'page', 'rows' => $live['pages'], 'noFilter' => true])
        @include('admin.website-analytics.table', ['title' => 'Countries now', 'key' => 'country', 'rows' => $live['countries'], 'noFilter' => true])
        @include('admin.website-analytics.table', ['title' => 'Channels now', 'key' => 'channel', 'rows' => $live['channels'], 'noFilter' => true])
    </div>
    @include('admin.website-analytics.events', ['rows' => $live['events']])
@endif

{{-- ================= ACQUISITION ================= --}}
@if ($tab === 'acquisition')
    <div class="wa-grid">
        @include('admin.website-analytics.table', ['title' => 'Channels', 'key' => 'channel', 'rows' => $channels, 'extra' => ['engagement_rate' => 'Engaged %', 'conversions' => 'Conversions'],
            'note' => 'Like Google Analytics: Organic Search, Direct, Referral, Organic Social, Email, Paid Search, Paid Social, plus AI assistants (ChatGPT, Perplexity, Claude, Gemini).'])
        @include('admin.website-analytics.table', ['title' => 'Source / medium', 'key' => 'source', 'rows' => $sources, 'sourceSplit' => true])
        @include('admin.website-analytics.table', ['title' => 'Campaigns (utm_campaign)', 'key' => 'campaign', 'rows' => $campaigns])
        @include('admin.website-analytics.table', ['title' => 'Landing pages', 'key' => 'page', 'rows' => $landing])
    </div>
    @include('admin.website-analytics.table', ['title' => 'Referring pages (full address)', 'key' => null, 'rows' => $referrers])
@endif

{{-- ================= ENGAGEMENT ================= --}}
@if ($tab === 'engagement')
    <div class="wa-kpis">
        <div><small>Engaged sessions</small><b>{{ $n($totals['engaged']) }}</b><span>10s+, 2+ pages, or a conversion</span></div>
        <div><small>Engagement rate</small><b>{{ $totals['engagement_rate'] }}%</b><span>Bounce rate {{ $totals['bounce_rate'] }}%</span></div>
        <div><small>Avg. engagement time</small><b>{{ $time($totals['engagement_time']) }}</b><span>Per session</span></div>
        <div><small>Views per session</small><b>{{ $totals['views_per_session'] }}</b><span>{{ $n($totals['views']) }} views</span></div>
        <div><small>Install clicks</small><b>{{ $n($totals['installs']) }}</b><span>{{ $n($totals['conversions']) }} conversions in all</span></div>
    </div>
    @include('admin.website-analytics.pages', ['title' => 'Pages and screens', 'rows' => $pages, 'full' => true])
    <div class="wa-grid">
        @include('admin.website-analytics.table', ['title' => 'Landing pages', 'key' => 'page', 'rows' => $landing])
    </div>
    @include('admin.website-analytics.events', ['rows' => $events])
@endif

{{-- ================= AUDIENCE ================= --}}
@if ($tab === 'audience')
    <div class="wa-kpis">
        <div><small>Users</small><b>{{ $n($totals['users']) }}</b><span>{{ $totals['users'] ? round($totals['new'] / $totals['users'] * 100) : 0 }}% new</span></div>
        <div><small>New users</small><b>{{ $n($totals['new']) }}</b><span>First visit in this period</span></div>
        <div><small>Returning users</small><b>{{ $n($totals['returning']) }}</b><span>Recognised with the cookie</span></div>
    </div>
    <div class="wa-grid">
        @include('admin.website-analytics.table', ['title' => 'Countries', 'key' => 'country', 'rows' => $countries])
        @include('admin.website-analytics.table', ['title' => 'Regions', 'key' => 'region', 'rows' => array_map(fn ($r) => $r + ['label' => $place($r['name']), 'value' => explode('|', (string) $r['name'])[0]], $regions)])
        @include('admin.website-analytics.table', ['title' => 'Cities', 'key' => 'city', 'rows' => array_map(fn ($r) => $r + ['label' => $place($r['name']), 'value' => explode('|', (string) $r['name'])[0]], $cities)])
        @include('admin.website-analytics.table', ['title' => 'Devices', 'key' => 'device', 'rows' => $devices])
        @include('admin.website-analytics.table', ['title' => 'Browsers', 'key' => null, 'rows' => $browsers])
        @include('admin.website-analytics.table', ['title' => 'Operating systems', 'key' => null, 'rows' => $systems])
        @include('admin.website-analytics.table', ['title' => 'Screen resolutions', 'key' => null, 'rows' => $screens])
        @include('admin.website-analytics.table', ['title' => 'Languages', 'key' => 'language', 'rows' => $languages])
        @include('admin.website-analytics.table', ['title' => 'Time zones', 'key' => null, 'rows' => $timezones])
    </div>
    @php($hmax = max(1, max(array_map('max', $heatmap))))
    <section class="ad-card">
        <h2>Users by day and hour <span class="ad-muted" style="font-weight:400;font-size:13px">— {{ $tz }}</span></h2>
        <div class="wa-heat">
            <span></span>@for ($hr = 0; $hr < 24; $hr++)<span style="text-align:center">{{ $hr % 3 === 0 ? $hr : '' }}</span>@endfor
            @foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $day)
                <span>{{ $day }}</span>
                @foreach ($heatmap[$i + 1] as $hr => $u)<i title="{{ $day }} {{ $hr }}:00 · {{ $u }} users" style="opacity:{{ $u ? max(.12, round($u / $hmax, 2)) : .05 }}"></i>@endforeach
            @endforeach
        </div>
    </section>
@endif

{{-- ================= VISITORS ================= --}}
@if ($tab === 'visitors')
    <form method="GET" action="{{ route('admin.site-analytics') }}" class="wa-bar">
        @foreach (array_filter(['tab' => 'visitors', 'range' => request('from') ? null : $range, 'from' => request('from'), 'to' => request('to')]) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
        @foreach ($filters as $k => $v)<input type="hidden" name="f[{{ $k }}]" value="{{ $v }}">@endforeach
        <input name="q" value="{{ request('q') }}" placeholder="Search name, email, IP, city, store or country code" style="min-width:320px;padding:8px 10px;border:1px solid var(--line);border-radius:8px">
        <button class="ad-btn primary">Search</button>
    </form>
    <section class="ad-card flush"><div class="ad-scroll"><table class="ad-table wa-table">
        <thead><tr><th>Visitor</th><th>Location</th><th>IP</th><th>Device</th><th>First came from</th><th class="num">Visits</th><th class="num">Pages</th><th>First seen</th><th>Last seen</th></tr></thead>
        <tbody>
            @forelse ($visitors as $v)
                <tr>
                    <td><a class="ad-strong" href="{{ route('admin.site-analytics.visitor', $v->id) }}">{{ $v->email ? ($v->name ?: $v->email) : 'Visitor #'.$v->id }}</a>@if ($v->email)<div class="ad-muted ad-small">{{ $v->email }}{{ $v->store_url ? ' · '.$v->store_url : '' }}</div>@endif @if ($v->consent)<span class="ad-badge ok">Cookie</span>@endif</td>
                    <td>{{ GeoIp::flag($v->country) }} {{ GeoIp::countryName($v->country) }}@if ($v->country) ({{ $v->country }})@endif<div class="ad-muted ad-small">{{ implode(', ', array_filter([$v->city, $v->region])) }}</div></td>
                    <td><code>{{ $v->ip ?: '—' }}</code></td>
                    <td>{{ $v->device }}<div class="ad-muted ad-small">{{ $v->browser }} {{ $v->browser_version }} · {{ $v->os }} {{ $v->os_version }}{{ $v->screen ? ' · '.$v->screen : '' }}</div></td>
                    <td>{{ $v->first_channel ?: '—' }}<div class="ad-muted ad-small">{{ $v->first_source ?: '(direct)' }} · {{ $v->first_landing }}</div></td>
                    <td class="num">{{ number_format($v->visits) }}</td>
                    <td class="num">{{ number_format($v->pageviews) }}</td>
                    <td>{{ Carbon\Carbon::parse($v->first_seen_at)->setTimezone($tz)->format('j M, H:i') }}</td>
                    <td>{{ Carbon\Carbon::parse($v->last_seen_at)->setTimezone($tz)->format('j M, H:i') }}</td>
                </tr>
            @empty <tr><td colspan="9" class="ad-empty">No visitors match.</td></tr> @endforelse
        </tbody>
    </table></div></section>
    <div class="ad-pager"><span>{{ number_format($visitors->total()) }} {{ \Illuminate\Support\Str::plural('visitor', $visitors->total()) }}</span>{{ $visitors->links('admin._pager') }}</div>
@endif

{{-- ================= SETTINGS ================= --}}
@if ($tab === 'settings')
    <section class="ad-card">
        <h2>Settings</h2>
        <form method="POST" action="{{ route('admin.site-analytics.settings') }}" class="ad-form" style="max-width:640px">
            @csrf
            <label>Cookie banner (recognising returning visitors)
                <select name="consent">
                    <option value="everywhere" @selected($settings['consent'] === 'everywhere')>Ask every visitor first (safest)</option>
                    <option value="eu" @selected($settings['consent'] === 'eu')>Ask only in the EU, EEA, UK and Switzerland</option>
                    <option value="off" @selected($settings['consent'] === 'off')>Never ask (no banner)</option>
                </select>
                <small class="ad-muted">Without the cookie a visitor counts as new each day, so returning users are only known with it. Laws differ by country (e.g. GDPR in Europe, DPDP in India): check what applies to you, and say what you do in your Cookie Policy.</small>
            </label>
            <label>Report time zone<input name="timezone" value="{{ $settings['timezone'] }}" placeholder="Asia/Kolkata"><small class="ad-muted">Days and hours in the reports use this time zone.</small></label>
            <label>IP addresses not counted<textarea name="exclude_ips" rows="3" placeholder="One per line">{{ implode("\n", $settings['exclude_ips']) }}</textarea><small class="ad-muted">Your own office or home IP, for example. Your IP right now: <code>{{ request()->ip() }}</code>. Signed-in Internal Admin users are never counted.</small></label>
            <div><button class="ad-btn primary">Save settings</button></div>
        </form>
    </section>
@endif

<p class="ad-muted ad-small">IP addresses are kept 90 days and visits 13 months. Locations: IP Geolocation by <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a>, accurate to the country and usually the region and city.</p>
@endsection
