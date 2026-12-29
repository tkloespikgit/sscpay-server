{{--
    收款链接落地页的外壳。

    独立于 Filament 面板：这是面向终端客户的公开页面，不能带任何后台的
    样式、脚本或导航。语言固定英文（lang="en"），不跟随 APP_LOCALE ——
    落地页只提供英文，见 lang/en/checkout.php 的说明。

    noindex：收款链接不应该被搜索引擎收录。slug 虽然不可猜测，但一旦被
    爬虫抓走并建了索引，链接就等于公开了。
--}}
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title')</title>
    @vite(['resources/css/app.css'])
    @stack('head')
</head>
<body class="checkout-page checkout-link antialiased">
    <div class="checkout-frame">
        <header class="checkout-header">
            <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                @if ($link->logoUrl())
                    <img src="{{ $link->logoUrl() }}" alt="" class="max-h-9 max-w-36 object-contain">
                @endif
                <h1 class="min-w-0 text-lg leading-tight font-bold tracking-tight wrap-anywhere sm:text-xl">{{ $link->title }}</h1>
            </div>
            <p class="flex shrink-0 items-center gap-1.5 text-xs text-slate-600">
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                    <rect x="5" y="10" width="14" height="11" rx="2"/>
                    <path d="M8 10V7a4 4 0 0 1 8 0v3M12 14v3" stroke-linecap="round"/>
                </svg>
                {{ __('checkout.sections.secure_checkout') }}
            </p>
        </header>
        <main>
            @yield('content')
        </main>
    </div>

    @stack('scripts')
</body>
</html>
