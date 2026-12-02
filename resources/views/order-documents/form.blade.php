@extends('order-documents.layout')
@section('main')
<div class="card">
    <ol class="steps"><li class="on">1. Your order</li><li>2. Code</li><li>3. Documents</li></ol>
    <h1>{{ $text['guest_title'] }}</h1>
    <p class="sub">Enter the email and order number from your order confirmation.</p>
    @if ($error === 'too_many')<p class="msg bad" role="alert">Too many tries. Please try again in 30 minutes.</p>
    @elseif ($error)<p class="msg bad" role="alert">We couldn't find documents for that order. Check the email and order number.</p>@endif
    @if ($errors->any())<p class="msg bad" role="alert">{{ $errors->first() }}</p>@endif
    <form method="POST" action="{{ route('order-documents.lookup', ['shop' => $shop]) }}">
        @csrf
        <label>Email<input type="email" name="email" value="{{ $email }}" autocomplete="email" required maxlength="190"></label>
        <label>Order number<input name="order" value="{{ $order }}" placeholder="#1001" required maxlength="40"></label>
        <button>Continue</button>
    </form>
    <p class="muted" style="margin-top:16px">We'll email a code to the address on the order before showing anything.</p>
</div>
@endsection
