@extends('checkout.layout')

@section('title', __('checkout.page_title', ['title' => $link->title]))

@section('content')
    <div class="checkout-message">
        <h2 class="text-lg font-semibold">{{ __('checkout.payment.title') }}</h2>
        <p class="mt-2 text-sm text-slate-600">{{ __('checkout.payment.body') }}</p>
        <p class="mt-6 text-sm text-slate-500">{{ __('checkout.result.order_no') }}: {{ $order->order_no }}</p>
        <a href="{{ $order->pay_url }}" class="mt-4 block break-all text-sm text-blue-600 underline">{{ $order->pay_url }}</a>
        <a href="{{ $order->pay_url }}" class="checkout-primary">
            {{ __('checkout.payment.continue') }}
        </a>
    </div>
@endsection
