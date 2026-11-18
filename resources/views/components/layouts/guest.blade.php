@props(['title' => null])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    <link rel="icon" href="/icon.svg?v=2" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="guest-canvas min-h-full text-slate-900 antialiased">
<a href="#main" class="sr-only z-50 rounded-lg bg-white px-4 py-3 font-medium text-brand-700 ring-2 ring-brand-600 focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Lewati ke konten utama</a>
<div class="relative mx-auto flex min-h-screen max-w-[26rem] flex-col justify-center px-4 py-12">
    <a href="/" class="mb-9 flex items-center justify-center gap-3 text-xl font-semibold tracking-tight text-zinc-950">
        <img src="/icon.svg?v=2" alt="" class="h-10 w-10 rounded-lg"> {{ config('app.name') }}
    </a>
    <main id="main" tabindex="-1" class="rounded-xl border border-zinc-200/90 bg-white/90 p-7 shadow-[0_1px_2px_rgb(9_9_11/0.04),0_24px_48px_-16px_rgb(49_46_129/0.18)] backdrop-blur focus:outline-none sm:p-9">
        @if ($title)<h1 class="mb-6 text-2xl font-semibold tracking-tight text-zinc-950">{{ $title }}</h1>@endif
        @if (session('status'))<x-ui.alert type="success" class="mb-5">{{ session('status') }}</x-ui.alert>@endif
        {{ $slot }}
    </main>
    <p class="mt-8 text-center text-sm text-zinc-500">Kelola keluarga dan keuangan rumah tangga, dengan aman.</p>
</div>
<div id="live-status" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
</body>
</html>
