@extends('admin.layout')
@section('title', 'Website visitor')
@section('content')
<p class="ad-crumbs"><a href="{{ route('admin.site-analytics') }}">Website analytics</a> / Visitor #{{ $v->id }}</p>
<div class="ad-head"><div><h1>{{ $v->email ? ($v->name ?: $v->email) : 'Visitor #'.$v->id }}</h1>
    <p>{{ $v->consent ? 'Accepted the cookie banner: recognised on every visit.' : 'No cookie: this is one day of visits.' }} First seen {{ \Illuminate\Support\Carbon::parse($v->first_seen_at)->toDayDateTimeString() }}, last seen {{ \Illuminate\Support\Carbon::parse($v->last_seen_at)->diffForHumans() }}.</p></div></div>

<div class="ad-grid-2">
    <section class="ad-card">
        <h2>Details</h2>
        <table class="ad-table"><tbody>
            @if ($v->email)<tr><td>Contact</td><td>{{ $v->name }} · {{ $v->email }}@if ($v->contact_submission_id) · <a href="{{ route('admin.contact.show', $v->contact_submission_id) }}">their message</a>@endif</td></tr>@endif
            @if ($v->store_url)<tr><td>Store</td><td>{{ $v->store_url }}</td></tr>@endif
            <tr><td>Country</td><td>{{ $v->country ?: 'Unknown' }}</td></tr>
            <tr><td>IP address</td><td><code>{{ $v->ip ?: 'Removed after 90 days' }}</code></td></tr>
            <tr><td>Device</td><td>{{ $v->device }} · {{ $v->browser }} · {{ $v->os }}</td></tr>
            <tr><td>Language</td><td>{{ $v->language ?: '—' }}</td></tr>
            <tr><td>First came from</td><td>{{ $v->first_source ?: 'Direct' }}@if ($v->first_referrer)<div class="ad-muted ad-small ad-clip">{{ $v->first_referrer }}</div>@endif</td></tr>
            <tr><td>First page</td><td>{{ $v->first_landing }}</td></tr>
        </tbody></table>
    </section>
    <section class="ad-card">
        <h2>Totals</h2>
        <div class="ad-kpis" style="margin:0">
            <div><small>Visits</small><b>{{ number_format($sessions) }}</b></div>
            <div><small>Pages</small><b>{{ number_format($v->pageviews) }}</b></div>
        </div>
    </section>
</div>

<section class="ad-card flush"><header><h2>Everything this visitor did</h2><span class="ad-muted">Newest first</span></header><div class="ad-scroll"><table class="ad-table">
    <thead><tr><th>When</th><th>What</th><th>Page</th><th>From</th><th class="num">Time on page</th></tr></thead>
    <tbody>
        @foreach ($hits as $h)
            <tr>
                <td>{{ \Illuminate\Support\Carbon::parse($h->created_at)->toDayDateTimeString() }}</td>
                <td>{{ $h->kind === 'view' ? 'Viewed' : 'Clicked '.($h->label ?: str_replace('_', ' ', $h->event)) }}</td>
                <td>{{ $h->path }}</td>
                <td>{{ $h->source ? $h->source.($h->campaign ? ' · '.$h->campaign : '') : '' }}</td>
                <td class="num">{{ $h->duration_ms ? round($h->duration_ms / 1000).'s' : '' }}</td>
            </tr>
        @endforeach
    </tbody>
</table></div></section>
@endsection
