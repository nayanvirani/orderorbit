@extends('admin.layout')
@section('title', 'Website analytics')
@section('content')
@php($fmtTime = fn ($s) => $s >= 60 ? intdiv($s, 60).'m '.($s % 60).'s' : $s.'s')
@php($maxDay = max(1, max(array_column($days, 'views') ?: [0])))
<div class="ad-head">
    <div><h1>Website analytics</h1><p>Visits to the public website (growvia.orderorbit.space): pages, where visitors came from, country, device and what they clicked. Crawlers and the Growvia team are left out.</p></div>
    <div class="ad-actions">@foreach ($ranges as $k => $label)<a class="ad-btn {{ $range === $k ? 'primary' : '' }}" href="{{ route('admin.site-analytics', ['range' => $k]) }}">{{ $label }}</a>@endforeach</div>
</div>
@unless ($geo)<div class="ad-note">The country database is downloading; countries show as Unknown until it's ready (a few minutes after a deploy).</div>@endunless

<div class="ad-kpis">
    <div><small>Visitors</small><b>{{ number_format($kpis['visitors']) }}</b><span>{{ number_format($kpis['new']) }} new · {{ $kpis['live'] }} on the site now</span></div>
    <div><small>Visits</small><b>{{ number_format($kpis['sessions']) }}</b><span>A visit ends after 30 minutes without a page view</span></div>
    <div><small>Page views</small><b>{{ number_format($kpis['views']) }}</b><span>{{ $kpis['sessions'] ? round($kpis['views'] / $kpis['sessions'], 1) : 0 }} pages a visit</span></div>
    <div><small>Time on page</small><b>{{ $fmtTime($kpis['time']) }}</b><span>Average, when the visitor left the page</span></div>
    <div><small>Bounce rate</small><b>{{ $kpis['bounce'] }}%</b><span>Visits with one page</span></div>
    <div><small>Install clicks</small><b>{{ number_format($kpis['installs']) }}</b><span>"Install app" buttons clicked</span></div>
</div>

<section class="ad-card">
    <h2>Page views by day</h2>
    <div style="display:flex;align-items:flex-end;gap:3px;height:140px;margin-top:10px" role="img" aria-label="Page views by day">
        @foreach ($days as $d => $n)
            <div title="{{ $d }}: {{ $n['views'] }} page views, {{ $n['visitors'] }} visitors" style="flex:1;min-width:2px;background:#5b45f0;border-radius:3px 3px 0 0;height:{{ max(1, round($n['views'] / $maxDay * 100)) }}%;opacity:{{ $n['views'] ? 1 : .15 }}"></div>
        @endforeach
    </div>
    <div class="ad-muted" style="display:flex;justify-content:space-between;font-size:12px;margin-top:6px"><span>{{ array_key_first($days) }}</span><span>{{ array_key_last($days) }}</span></div>
</section>

<div class="ad-grid-2">
    <section class="ad-card flush"><header><h2>Pages</h2></header><div class="ad-scroll"><table class="ad-table">
        <thead><tr><th>Page</th><th class="num">Views</th><th class="num">Visitors</th><th class="num">Time</th></tr></thead>
        <tbody>@forelse ($pages as $p)<tr><td><a href="{{ url($p->path) }}" target="_blank" rel="noopener">{{ $p->path }}</a></td><td class="num">{{ number_format($p->views) }}</td><td class="num">{{ number_format($p->visitors) }}</td><td class="num">{{ $p->ms ? $fmtTime((int) round($p->ms / 1000)) : '—' }}</td></tr>@empty<tr><td colspan="4" class="ad-empty">No visits yet.</td></tr>@endforelse</tbody>
    </table></div></section>
    <section class="ad-card flush"><header><h2>Where visitors came from</h2></header><div class="ad-scroll"><table class="ad-table">
        <thead><tr><th>Source</th><th>Type</th><th class="num">Visits</th></tr></thead>
        <tbody>@forelse ($sources as $s)<tr><td>{{ $s->source }}</td><td>{{ $s->medium ?: ($s->source === 'Direct' ? 'Typed or bookmarked' : '') }}</td><td class="num">{{ number_format($s->sessions) }}</td></tr>@empty<tr><td colspan="3" class="ad-empty">No visits yet.</td></tr>@endforelse</tbody>
    </table></div>
    @if ($campaigns->isNotEmpty())<div class="ad-scroll"><table class="ad-table"><thead><tr><th>Campaign (utm_campaign)</th><th class="num">Visits</th></tr></thead><tbody>@foreach ($campaigns as $c)<tr><td>{{ $c->campaign }}</td><td class="num">{{ number_format($c->sessions) }}</td></tr>@endforeach</tbody></table></div>@endif
    </section>
</div>

<div class="ad-grid-2">
    @foreach (['Countries' => $countries, 'Devices' => $devices, 'Browsers' => $browsers, 'Systems' => $systems] as $title => $list)
        @php($total = max(1, $list->sum('n')))
        <section class="ad-card">
            <h2>{{ $title }}</h2>
            @forelse ($list as $row)
                <div style="margin:8px 0">
                    <div style="display:flex;justify-content:space-between;font-size:14px"><span>{{ $row->name }}</span><span><b>{{ number_format($row->n) }}</b> · {{ round($row->n / $total * 100) }}%</span></div>
                    <div style="height:6px;border-radius:3px;background:#ecebf3;overflow:hidden;margin-top:3px"><i style="display:block;height:100%;width:{{ round($row->n / $total * 100) }}%;background:#5b45f0"></i></div>
                </div>
            @empty<p class="ad-muted">No visits yet.</p>@endforelse
        </section>
    @endforeach
</div>

<section class="ad-card flush"><header><h2>Clicks</h2><span class="ad-muted">Buttons tracked on the website, such as Install app</span></header><div class="ad-scroll"><table class="ad-table">
    <thead><tr><th>Click</th><th>Button</th><th>Page</th><th class="num">Times</th></tr></thead>
    <tbody>@forelse ($clicks as $c)<tr><td>{{ str_replace('_', ' ', $c->event) }}</td><td>{{ $c->label }}</td><td>{{ $c->path }}</td><td class="num">{{ number_format($c->n) }}</td></tr>@empty<tr><td colspan="4" class="ad-empty">No clicks yet.</td></tr>@endforelse</tbody>
</table></div></section>

<section class="ad-card flush"><header><h2>Recent visitors</h2><span class="ad-muted">Returning visitors are recognised when they accepted the cookie banner; others count as new each day</span></header><div class="ad-scroll"><table class="ad-table">
    <thead><tr><th>Visitor</th><th>Country</th><th>IP</th><th>Device</th><th>First came from</th><th class="num">Visits</th><th class="num">Pages</th><th>Last seen</th></tr></thead>
    <tbody>
        @forelse ($recent as $v)
            <tr>
                <td><a class="ad-strong" href="{{ route('admin.site-analytics.visitor', $v->id) }}">{{ $v->email ? ($v->name ?: $v->email) : 'Visitor #'.$v->id }}</a>@if ($v->email)<div class="ad-muted ad-small">{{ $v->email }}{{ $v->store_url ? ' · '.$v->store_url : '' }}</div>@endif @if ($v->consent)<span class="ad-badge ok">Cookie</span>@endif</td>
                <td>{{ $v->country ?: '—' }}</td>
                <td><code>{{ $v->ip ?: '—' }}</code></td>
                <td>{{ $v->device }} · {{ $v->browser }} · {{ $v->os }}</td>
                <td>{{ $v->first_source ?: 'Direct' }}<div class="ad-muted ad-small">{{ $v->first_landing }}</div></td>
                <td class="num">{{ number_format($v->visits) }}</td>
                <td class="num">{{ number_format($v->pageviews) }}</td>
                <td>{{ \Illuminate\Support\Carbon::parse($v->last_seen_at)->diffForHumans() }}</td>
            </tr>
        @empty <tr><td colspan="8" class="ad-empty">No visitors yet.</td></tr> @endforelse
    </tbody>
</table></div></section>
<p class="ad-muted ad-small">IP addresses are kept 90 days and visits 13 months. Countries: IP Geolocation by <a href="https://db-ip.com" target="_blank" rel="noopener">DB-IP</a>.</p>
@endsection
