{{-- Pages with title, views, users, time, scroll depth, entrances and exits. --}}
@php($timeFmt = fn ($s) => $s >= 60 ? floor($s / 60).'m '.str_pad($s % 60, 2, '0', STR_PAD_LEFT).'s' : $s.'s')
<section class="ad-card flush">
    <header><h2>{{ $title }}</h2>@isset($export)<a class="ad-btn" href="{{ $csv($export) }}" title="Download this table as CSV">CSV</a>@endisset</header>
    <div class="ad-scroll"><table class="ad-table wa-table">
        <thead><tr><th>Page</th><th class="num">Views</th><th class="num">Users</th><th class="num">Avg. time</th>@if (! empty($full))<th class="num">Scrolled</th><th class="num">Entrances</th><th class="num">Exits</th>@endif</tr></thead>
        <tbody>
            @forelse ($rows as $p)
                <tr>
                    <td style="max-width:460px;overflow-wrap:anywhere"><a class="wa-f" href="{{ $filterUrl('page', $p['name']) }}" title="Filter the report by this page">{{ $p['name'] }}</a>
                        <a href="{{ url($p['name']) }}" target="_blank" rel="noopener" title="Open the page">↗</a>@if ($p['title'])<div class="ad-muted ad-small">{{ $p['title'] }}</div>@endif</td>
                    <td class="num">{{ number_format($p['views']) }}</td>
                    <td class="num">{{ number_format($p['users']) }}</td>
                    <td class="num">{{ $p['seconds'] ? $timeFmt($p['seconds']) : '—' }}</td>
                    @if (! empty($full))<td class="num">{{ $p['scroll'] !== null ? $p['scroll'].'%' : '—' }}</td><td class="num">{{ number_format($p['entrances']) }}</td><td class="num">{{ number_format($p['exits']) }}</td>@endif
                </tr>
            @empty <tr><td colspan="{{ empty($full) ? 4 : 7 }}" class="ad-empty">No data for this period.</td></tr> @endforelse
        </tbody>
    </table></div>
</section>
