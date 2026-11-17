@props(['title' => null])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-gradient-to-br from-brand-50 via-white to-slate-100 text-slate-900 antialiased">
<a href="#main" class="sr-only z-50 rounded-lg bg-white px-4 py-3 font-semibold text-brand-700 shadow-sm ring-2 ring-brand-700 focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Lewati ke konten utama</a>
<div class="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4 py-10">
    <a href="/" class="mb-8 flex items-center justify-center gap-3 text-xl font-semibold tracking-tight text-brand-800">
        <img src="/icon.svg" alt="" class="h-11 w-11 rounded-md"> {{ config('app.name') }}
    </a>
    <main id="main" tabindex="-1" class="rounded-md border border-slate-200 bg-white p-6 focus:outline-none sm:p-8">
        @if ($title)<h1 class="mb-5 text-xl font-semibold">{{ $title }}</h1>@endif
        @if (session('status'))<x-ui.alert type="success" class="mb-4">{{ session('status') }}</x-ui.alert>@endif
        {{ $slot }}
    </main>
</div>
</body>
</html>
