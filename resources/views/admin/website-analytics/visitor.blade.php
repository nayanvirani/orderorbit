@extends('admin.layout')
@section('title', 'Website visitor')
@section('content')
@php
    use App\Support\GeoIp;
    $at = fn ($t) => \Illuminate\Support\Carbon::parse($t)->setTimezone($tz);
    $events = $hits->where('kind', 'event')->groupBy('session_key');
    $names = ['cta_install_clicked' => 'Clicked Install app', 'contact_submitted' => 'Sent the contact form', 'outbound_click' => 'Opened a link to'];
@endphp
<p class="ad-crumbs"><a href="{{ route('admin.site-analytics', ['tab' => 'visitors']) }}">Website analytics</a> / Visitor #{{ $v->id }}</p>
<div class="ad-head"><div><h1>{{ $v->email ? ($v->name ?: $v->email) : 'Visitor #'.$v->id }}</h1>
    <p>{{ $v->consent ? 'Has the cookie: recognised on every visit.' : 'No cookie: this is one day of visits.' }} First seen {{ $at($v->first_seen_at)->format('j M Y, H:i') }}, last seen {{ $at($v->last_seen_at)->diffForHumans() }} ({{ $tz }}).</p></div></div>

<div class="ad-kpis">
    <div><small>Visits</small><b>{{ number_format($sessions->count()) }}</b></div>
    <div><small>Pages viewed</small><b>{{ number_format($v->pageviews) }}</b></div>
    <div><small>Time on site</small><b>{{ round($hits->sum('duration_ms') / 60000, 1) }} min</b></div>
    <div><small>Clicks</small><b>{{ number_format($hits->where('kind', 'event')->count()) }}</b></div>
</div>

<div class="ad-grid-2">
    <section class="ad-card">
        <h2>Who</h2>
        <table class="ad-table"><tbody>
            @foreach ($installs as $i)<tr><td>Installed the app</td><td><b>{{ $i->shop_domain }}</b> · {{ $at($i->installed_at)->format('j M Y, H:i') }} <span class="ad-muted ad-small">(matched by {{ $i->matched_by === 'ip+install-click' ? 'IP and an Install click' : 'IP' }})</span></td></tr>@endforeach
            @if ($v->email)<tr><td>Contact</td><td>{{ $v->name }} · {{ $v->email }}@if ($v->contact_submission_id) · <a href="{{ route('admin.contact.show', $v->contact_submission_id) }}">their message</a>@endif</td></tr>@endif
            @if ($v->store_url)<tr><td>Store</td><td>{{ $v->store_url }}</td></tr>@endif
            <tr><td>Location</td><td>{{ GeoIp::flag($v->country) }} {{ implode(', ', array_filter([$v->city, $v->region, GeoIp::countryName($v->country)])) }}@if ($v->country) ({{ $v->country }})@endif</td></tr>
            <tr><td>IP address</td><td><code>{{ $v->ip ?: 'Removed after 90 days' }}</code></td></tr>
            <tr><td>Time zone</td><td>{{ $v->timezone ?: '—' }}</td></tr>
            <tr><td>Language</td><td>{{ $v->language ?: '—' }}</td></tr>
        </tbody></table>
    </section>
    <section class="ad-card">
        <h2>Device and first visit</h2>
        <table class="ad-table"><tbody>
            <tr><td>Device</td><td>{{ $v->device }}{{ $v->screen ? ' · '.$v->screen.' screen' : '' }}</td></tr>
            <tr><td>Browser</td><td>{{ $v->browser }} {{ $v->browser_version }}</td></tr>
            <tr><td>System</td><td>{{ $v->os }} {{ $v->os_version }}</td></tr>
            <tr><td>First came from</td><td>{{ $v->first_channel ?: '—' }} · {{ $v->first_source ?: '(direct)' }}@if ($v->first_referrer)<div class="ad-muted ad-small" style="overflow-wrap:anywhere">{{ $v->first_referrer }}</div>@endif</td></tr>
            <tr><td>First page</td><td>{{ $v->first_landing }}</td></tr>
        </tbody></table>
    </section>
</div>

<h2 style="margin:20px 0 10px">Visits, newest first</h2>
@foreach ($sessions as $key => $views)
    @php($ordered = $views->sortBy('created_at'))
    @php($first = $ordered->first())
    <section class="ad-card flush">
        <header><h2 style="font-size:15px">{{ $at($first->created_at)->format('D j M Y, H:i') }} · {{ $views->count() }} {{ \Illuminate\Support\Str::plural('page', $views->count()) }}</h2>
            <span class="ad-muted ad-small">{{ $first->channel ?: '—' }} · {{ $first->source ?: '(direct)' }}{{ $first->campaign ? ' · '.$first->campaign : '' }} · {{ GeoIp::flag($first->country) }} {{ $first->city ?: GeoIp::countryName($first->country) }}</span></header>
        <div class="ad-scroll"><table class="ad-table">
            <thead><tr><th>Time</th><th>Page</th><th class="num">Time on page</th><th class="num">Scrolled</th></tr></thead>
            <tbody>
                @foreach ($ordered as $h)
                    <tr><td>{{ $at($h->created_at)->format('H:i:s') }}</td><td style="overflow-wrap:anywhere">{{ $h->path }}@if ($h->title)<div class="ad-muted ad-small">{{ $h->title }}</div>@endif</td>
                        <td class="num">{{ $h->duration_ms ? round($h->duration_ms / 1000).'s' : '—' }}</td><td class="num">{{ $h->scroll_pct !== null ? $h->scroll_pct.'%' : '—' }}</td></tr>
                @endforeach
                @foreach ($events[$key] ?? [] as $e)
                    <tr><td>{{ $at($e->created_at)->format('H:i:s') }}</td><td colspan="3">⚡ {{ $names[$e->event] ?? str_replace('_', ' ', $e->event) }} {{ $e->label }} <span class="ad-muted">on {{ $e->path }}</span></td></tr>
                @endforeach
            </tbody>
        </table></div>
    </section>
@endforeach
@endsection
