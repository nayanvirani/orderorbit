{{-- Clicks and other events. --}}
@php($names = ['cta_install_clicked' => 'Install app clicked', 'contact_submitted' => 'Contact form sent', 'outbound_click' => 'Link to another site'])
<section class="ad-card flush">
    <header><h2>Events</h2><span class="ad-muted ad-small">Install app and contact form count as conversions</span>@isset($export)<a class="ad-btn" href="{{ $csv($export) }}" title="Download this table as CSV">CSV</a>@endisset</header>
    <div class="ad-scroll"><table class="ad-table wa-table">
        <thead><tr><th>Event</th><th>Detail</th><th class="num">Count</th><th class="num">Users</th></tr></thead>
        <tbody>
            @forelse ($rows as $e)<tr><td>{{ $names[$e['event']] ?? str_replace('_', ' ', $e['event']) }}@if (in_array($e['event'], \App\Services\Website\SiteReport::CONVERSIONS, true)) <span class="ad-badge ok">Conversion</span>@endif</td><td style="overflow-wrap:anywhere">{{ $e['label'] }}</td><td class="num">{{ number_format($e['n']) }}</td><td class="num">{{ number_format($e['users']) }}</td></tr>
            @empty <tr><td colspan="4" class="ad-empty">No events for this period.</td></tr> @endforelse
        </tbody>
    </table></div>
</section>
