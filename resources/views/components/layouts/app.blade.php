@props(['title' => null, 'wide' => false])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0f766e">
    <title>{{ $title ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-slate-50 text-slate-900 antialiased" x-data="{ menu: false }">
<div class="flex min-h-screen">
    {{-- Sidebar --}}
    <aside class="fixed inset-y-0 left-0 z-30 w-64 -translate-x-full transform bg-brand-800 text-brand-50 transition md:static md:translate-x-0"
           :class="{ 'translate-x-0': menu }" x-cloak>
        <div class="flex h-16 items-center gap-2 px-5 text-lg font-semibold">
            <img src="/icon.svg" alt="" class="h-8 w-8"> Household
        </div>
        <nav class="space-y-1 px-3 py-2" aria-label="Navigasi utama">
            @foreach (($nav ?? []) as $key => $item)
                <a href="{{ route($item['route']) }}"
                   @class(['block rounded-lg px-3 py-2 text-sm font-medium hover:bg-brand-700', 'bg-brand-700' => request()->routeIs($item['match'])])>
                    {{ $item['label'] }}
                </a>
            @endforeach
        </nav>
    </aside>
    <div class="fixed inset-0 z-20 bg-black/40 md:hidden" x-show="menu" @click="menu = false" x-cloak></div>

    <div class="flex min-w-0 flex-1 flex-col">
        <header class="flex h-16 items-center gap-3 border-b border-slate-200 bg-white px-4">
            <button type="button" class="rounded-lg p-2 hover:bg-slate-100 md:hidden" @click="menu = true" aria-label="Buka menu">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>

            @if (! empty($households))
                <form method="POST" action="{{ route('households.switch') }}" class="min-w-0">
                    @csrf
                    <label class="sr-only" for="household-switch">Rumah tangga aktif</label>
                    <select id="household-switch" name="household_id" onchange="this.form.submit()"
                            class="max-w-[14rem] truncate rounded-lg border-slate-300 bg-slate-50 py-1.5 text-sm">
                        @foreach ($households as $h)
                            <option value="{{ $h->id }}" @selected($currentHousehold && $currentHousehold->id === $h->id)>{{ $h->name }}</option>
                        @endforeach
                    </select>
                </form>
            @endif

            <div class="ml-auto flex items-center gap-3 text-sm">
                @isset($headerExtra){{ $headerExtra }}@endisset
                @if (isset($unreadNotifications) && Route::has('notifications.index'))
                    <a href="{{ route('notifications.index') }}" class="relative rounded-lg p-2 text-slate-600 hover:bg-slate-100" aria-label="Notifikasi{{ $unreadNotifications ? ', '.$unreadNotifications.' belum dibaca' : '' }}">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 17h5l-1.4-1.4A2 2 0 0 1 18 14.2V11a6 6 0 1 0-12 0v3.2a2 2 0 0 1-.6 1.4L4 17h5m6 0a3 3 0 1 1-6 0"/></svg>
                        @if ($unreadNotifications > 0)<span class="absolute -right-0.5 -top-0.5 rounded-full bg-red-600 px-1.5 text-xs font-medium text-white">{{ $unreadNotifications > 99 ? '99+' : $unreadNotifications }}</span>@endif
                    </a>
                @endif
                <a href="{{ route('account.show') }}" class="hidden text-slate-600 hover:text-slate-900 sm:inline">{{ auth()->user()->name }}</a>
                <form method="POST" action="{{ route('logout') }}">@csrf
                    <button class="rounded-lg px-3 py-1.5 text-slate-600 hover:bg-slate-100">Keluar</button>
                </form>
            </div>
        </header>

        <main class="mx-auto w-full {{ $wide ? 'max-w-7xl' : 'max-w-5xl' }} flex-1 space-y-4 p-4 md:p-6">
            @if ($title)<h1 class="text-2xl font-semibold tracking-tight">{{ $title }}</h1>@endif
            @if (session('status'))<x-ui.alert type="success">{{ session('status') }}</x-ui.alert>@endif
            @if ($errors->any() && ! $errors->has('code') )
                <x-ui.alert type="error">
                    <ul class="list-inside list-disc">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                </x-ui.alert>
            @endif
            {{ $slot }}
        </main>
    </div>
</div>
</body>
</html>
