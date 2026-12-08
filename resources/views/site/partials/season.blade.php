{{--
    Seasonal look (App\Support\SiteSeason): the look's palette and decorations over the normal design.
    $part: 'head' (styles) or 'top' (the holiday bar above the header and the moving decorations).
--}}
@php($seasonKey = \App\Support\SiteSeason::current())
@php($season = \App\Support\SiteSeason::look($seasonKey))
@if ($season)
@if ($part === 'head')
<link rel="stylesheet" href="{{ asset('css/seasons/base.css') }}?v={{ filemtime(public_path('css/seasons/base.css')) }}">
@if (is_file(public_path("css/seasons/{$seasonKey}.css")))
<link rel="stylesheet" href="{{ asset("css/seasons/{$seasonKey}.css") }}?v={{ filemtime(public_path("css/seasons/{$seasonKey}.css")) }}">
@endif
@else
@php([$pc, $pm, $ps, $px, $pd, $pr] = $season['particles'] + [36, 18, 3, 5, 9, 10])
<div class="xmas-ribbon" role="region" aria-label="{{ \App\Support\SiteSeason::FESTIVALS[$season['festival']] ?? 'Season' }}">
    <div class="wrap">
        <span><span class="xmas-star" aria-hidden="true">{{ $season['icon'] }}</span> {{ $season['text'] }} <a href="{{ route('site.templates') }}">See the templates</a></span>
        @if (\App\Support\SiteSeason::previewing())
            <span class="xmas-preview">Preview: {{ \App\Support\SiteSeason::label($seasonKey) }}@if ($c = \App\Support\SiteSeason::previewCountry()) · {{ \App\Support\GeoIp::flag($c) }} {{ $c }}@endif · only you see this <a href="{{ url()->current() }}?season=off">Exit</a></span>
        @endif
    </div>
</div>
<div class="xmas-snow" aria-hidden="true" data-xmas-snow data-p="{{ json_encode([$pc, $pm, $ps, $px, $pd, $pr]) }}"></div>
<script>
(function () {
    if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var box = document.querySelector('[data-xmas-snow]'), p = JSON.parse(box.getAttribute('data-p'));
    var count = window.innerWidth < 700 ? p[1] : p[0];
    for (var i = 0; i < count; i++) {
        var f = document.createElement('i'), size = p[2] + Math.random() * p[3];
        f.style.cssText = 'left:' + (Math.random() * 100) + '%;width:' + size + 'px;height:' + size + 'px;opacity:' + (0.5 + Math.random() * 0.5)
            + ';animation-duration:' + (p[4] + Math.random() * p[5]) + 's;animation-delay:-' + (Math.random() * 18) + 's;--drift:' + (Math.random() * 80 - 40) + 'px';
        box.appendChild(f);
    }
})();
</script>
@endif
@endif
