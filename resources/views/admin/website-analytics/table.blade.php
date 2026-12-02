{{-- One dimension: name (click to filter the report by it), users, sessions, views and time. --}}
@php
    $tot = max(1, array_sum(array_column($rows, 'users')));
    $timeFmt = fn ($s) => $s >= 60 ? floor($s / 60).'m '.str_pad($s % 60, 2, '0', STR_PAD_LEFT).'s' : $s.'s';
@endphp
<section class="ad-card flush">
    <header><h2>{{ $title }}</h2>@isset($note)<span class="ad-muted ad-small">{{ $note }}</span>@endisset @isset($export)<a class="ad-btn" href="{{ $csv($export) }}" title="Download this table as CSV">CSV</a>@endisset</header>
    <div class="ad-scroll"><table class="ad-table wa-table">
        <thead><tr><th>{{ $title }}</th><th class="num">Users</th><th class="num">Sessions</th><th class="num">Views</th><th class="num">Avg. time</th>@foreach ($extra ?? [] as $label)<th class="num">{{ $label }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse ($rows as $r)
                @php($label = $r['label'] ?? ($r['name'] === null || $r['name'] === '' ? '(not set)' : $r['name']))
                @php($value = $r['value'] ?? $r['name'])
                @if (! empty($sourceSplit))@php($value = trim(explode(' / ', (string) $r['name'])[0]))@php($value = $value === '(direct)' ? null : $value)@endif
                <tr>
                    <td style="max-width:380px;overflow-wrap:anywhere">
                        @if ($key && empty($noFilter))<a class="wa-f" href="{{ $filterUrl($key, $value) }}" title="Filter the report by this">{{ $label }}</a>@else{{ $label }}@endif
                        <span class="wa-pct"><i style="width:{{ round($r['users'] / $tot * 100) }}%"></i></span>
                    </td>
                    <td class="num">{{ number_format($r['users']) }} <span class="ad-muted ad-small">{{ round($r['users'] / $tot * 100) }}%</span></td>
                    <td class="num">{{ number_format($r['sessions']) }}</td>
                    <td class="num">{{ number_format($r['views']) }}</td>
                    <td class="num">{{ $r['seconds'] ? $timeFmt($r['seconds']) : '—' }}</td>
                    @foreach ($extra ?? [] as $k => $label)<td class="num">{{ $r[$k] ?? '' }}{{ $k === 'engagement_rate' ? '%' : '' }}</td>@endforeach
                </tr>
            @empty <tr><td colspan="{{ 5 + count($extra ?? []) }}" class="ad-empty">No data for this period.</td></tr> @endforelse
        </tbody>
    </table></div>
</section>
