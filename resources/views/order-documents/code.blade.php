@extends('order-documents.layout')
@section('main')
<div class="card">
    <ol class="steps"><li class="ok">1. Your order</li><li class="on">2. Code</li><li>3. Documents</li></ol>
    <h1>Check your email</h1>
    <p class="sub">We sent a 6-digit code to <b>{{ $email }}</b>. It works for {{ \App\Services\OrderPage\OrderFiles::CODE_MINUTES }} minutes.</p>
    @if ($error === 'resent')<p class="msg info" role="status">We sent a new code. Use the newest one.</p>
    @elseif ($error === 'expired')<p class="msg bad" role="alert">This code has expired. Send a new code.</p>
    @elseif ($error === 'used_up')<p class="msg bad" role="alert">Too many wrong codes. Send a new code.</p>
    @elseif ($error === 'too_many')<p class="msg bad" role="alert">Too many tries. Please try again in 30 minutes.</p>
    @elseif (is_string($error) && str_starts_with($error, 'wrong:'))<p class="msg bad" role="alert">That code isn't right. {{ substr($error, 6) }} {{ substr($error, 6) === '1' ? 'try' : 'tries' }} left.</p>@endif
    <form method="POST" action="{{ route('order-documents.verify', ['shop' => $shop]) }}">
        @csrf
        <label>Code<input class="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus></label>
        <button>Show my documents</button>
    </form>
    <form method="POST" action="{{ route('order-documents.resend', ['shop' => $shop]) }}" style="margin-top:14px" class="muted">
        @csrf Didn't get it? <button class="link" @disabled($wait > 0)>Send again</button>@if ($wait > 0) (in {{ $wait }} seconds)@endif
        · <a href="{{ route('order-documents.form', ['shop' => $shop]) }}" style="color:inherit">Use other details</a>
    </form>
</div>
@endsection
