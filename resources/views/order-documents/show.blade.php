@extends('order-documents.layout')
@section('head')<meta http-equiv="refresh" content="240">@endsection
@section('main')
<div class="card">
    <ol class="steps"><li class="ok">1. Your order</li><li class="ok">2. Code</li><li class="on">3. Documents</li></ol>
    <div class="row">
        <div><h1>Order {{ $order->order_name }} · {{ $text['title'] }}</h1>
            <p class="sub">✓ Verified with {{ $email }} · open for {{ $minutes }} more {{ $minutes === 1 ? 'minute' : 'minutes' }} on this device</p></div>
        <form method="POST" action="{{ route('order-documents.done', ['shop' => $shop]) }}">@csrf<button class="light">Done</button></form>
    </div>
    @if ($text['intro'])<p class="sub" style="margin-top:-8px">{{ $text['intro'] }}</p>@endif
    @foreach ($items as $item)
        @continue(! $item['files'] && ! $showEmpty)
        <div class="item">
            @if ($item['image'])<img src="{{ $item['image'] }}" alt="">@endif
            <div style="flex:1;min-width:0">
                <b>{{ $item['title'] }}</b>@if ($item['variant'])<div class="muted">{{ $item['variant'] }}</div>@endif
                @forelse ($item['files'] as $f)
                    <div class="file"><div class="nm"><b>{{ $f['name'] }}</b><span>{{ $f['type'] }}{{ $showSize ? ' · '.$f['size'] : '' }}</span></div>
                        <a class="btn" href="{{ $f['url'] }}" target="_blank" rel="noopener">{{ $text['button'] }}</a></div>
                @empty
                    <div class="empty">{{ $text['empty'] }}</div>
                @endforelse
            </div>
        </div>
    @endforeach
    <p class="muted" style="margin-top:14px">To see another order, press Done and start again. Each order needs its own code.</p>
</div>
@endsection
