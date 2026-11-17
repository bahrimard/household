@props(['title' => null, 'wide' => false])
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#134e4a">
    <title>{{ $title ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-slate-100 text-slate-900 antialiased"
      x-data="{
          menu: false,
          desktop: window.matchMedia('(min-width: 768px)').matches,
          init() {
              const mq = window.matchMedia('(min-width: 768px)');
              mq.addEventListener('change', e => { this.desktop = e.matches; if (e.matches) this.menu = false; });
          },
          openMenu() { this.menu = true; this.$nextTick(() => this.$refs.closeMenu.focus()); },
          closeMenu() { this.menu = false; this.$nextTick(() => this.$refs.openMenu.focus()); },
      }"
      @keydown.escape.window="if (menu) closeMenu()">
<a href="#main" class="sr-only z-50 rounded-lg bg-white px-4 py-3 font-semibold text-brand-700 shadow-sm ring-2 ring-brand-700 focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Lewati ke konten utama</a>

<div class="flex min-h-screen">
    {{-- Sidebar. Saat tertutup di layar kecil, menu di-inert agar tidak bisa difokus lewat keyboard. --}}
    <aside id="sidebar"
           class="fixed inset-y-0 left-0 z-30 flex w-72 -translate-x-full transform flex-col bg-brand-800 text-brand-50 transition-transform duration-200 md:static md:w-64 md:translate-x-0 md:shadow-none"
           :class="{ 'translate-x-0': menu }"
           :inert="! desktop && ! menu">
        <div class="flex h-16 shrink-0 items-center justify-between gap-2 px-5">
            <a href="{{ route('dashboard') }}" class="flex items-center gap-3 rounded-lg text-lg font-semibold tracking-tight text-white">
                <img src="/icon.svg" alt="" class="h-9 w-9 rounded-lg"> Household
            </a>
            <button type="button" x-ref="closeMenu" class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-brand-50 hover:bg-brand-700 md:hidden" @click="closeMenu()" aria-label="Tutup menu">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>
        <nav class="flex-1 space-y-1 overflow-y-auto px-3 py-3" aria-label="Navigasi utama">
            @foreach (($nav ?? []) as $key => $item)
                @php($active = request()->routeIs($item['match']))
                <a href="{{ route($item['route']) }}" @if ($active) aria-current="page" @endif
                   @class([
                       'flex min-h-11 items-center rounded-lg px-3 py-2.5 text-[0.9375rem] font-normal transition-colors hover:bg-brand-700 hover:text-white',
                       'bg-white text-brand-900 hover:bg-white hover:text-brand-900' => $active,
                       'text-brand-50' => ! $active,
                   ])>
                    {{ $item['label'] }}
                </a>
            @endforeach
        </nav>
    </aside>
    <div class="fixed inset-0 z-20 bg-slate-900/50 md:hidden" x-show="menu" x-transition.opacity @click="closeMenu()" aria-hidden="true" x-cloak></div>

    <div class="flex min-w-0 flex-1 flex-col">
        <header class="sticky top-0 z-10 flex min-h-16 items-center gap-3 border-b border-slate-200 bg-white px-4 md:px-6">
            <button type="button" x-ref="openMenu" class="inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100 md:hidden" @click="openMenu()"
                    aria-label="Buka menu" aria-controls="sidebar" :aria-expanded="menu.toString()">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
            </button>

            @if (! empty($households))
                <form method="POST" action="{{ route('households.switch') }}" class="min-w-0">
                    @csrf
                    <label class="sr-only" for="household-switch">Rumah tangga aktif</label>
                    <select id="household-switch" name="household_id" onchange="this.form.submit()" class="max-w-[14rem] truncate font-medium sm:max-w-xs">
                        @foreach ($households as $h)
                            <option value="{{ $h->id }}" @selected($currentHousehold && $currentHousehold->id === $h->id)>{{ $h->name }}</option>
                        @endforeach
                    </select>
                </form>
            @endif

            <div class="ml-auto flex items-center gap-1 text-sm sm:gap-2">
                @isset($headerExtra){{ $headerExtra }}@endisset
                @if (isset($unreadNotifications) && Route::has('notifications.index'))
                    <a href="{{ route('notifications.index') }}" class="relative inline-flex h-11 w-11 items-center justify-center rounded-lg text-slate-700 hover:bg-slate-100" aria-label="Notifikasi{{ $unreadNotifications ? ', '.$unreadNotifications.' belum dibaca' : '' }}">
                        <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 17h5l-1.4-1.4A2 2 0 0 1 18 14.2V11a6 6 0 1 0-12 0v3.2a2 2 0 0 1-.6 1.4L4 17h5m6 0a3 3 0 1 1-6 0"/></svg>
                        @if ($unreadNotifications > 0)<span class="absolute right-0 top-0 min-w-5 rounded-sm bg-red-700 px-1.5 text-center text-xs font-semibold leading-5 text-white" aria-hidden="true">{{ $unreadNotifications > 99 ? '99+' : $unreadNotifications }}</span>@endif
                    </a>
                @endif
                <a href="{{ route('account.show') }}" class="hidden min-h-11 items-center rounded-lg px-3 font-medium text-slate-800 hover:bg-slate-100 sm:inline-flex">{{ auth()->user()->name }}</a>
                <form method="POST" action="{{ route('logout') }}">@csrf
                    <button class="btn btn-ghost">Keluar</button>
                </form>
            </div>
        </header>

        <main id="main" tabindex="-1" class="mx-auto w-full {{ $wide ? 'max-w-7xl' : 'max-w-5xl' }} flex-1 space-y-5 p-4 focus:outline-none md:p-8">
            @if ($title)<h1 class="text-2xl font-semibold text-slate-900 md:text-[1.75rem]">{{ $title }}</h1>@endif
            @if (session('status'))<x-ui.alert type="success">{{ session('status') }}</x-ui.alert>@endif
            @if ($errors->any() && ! $errors->has('code') )
                <x-ui.alert type="error">
                    <p class="font-semibold">Ada isian yang perlu diperbaiki:</p>
                    <ul class="mt-1 list-inside list-disc">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                </x-ui.alert>
            @endif
            {{ $slot }}
        </main>
    </div>
</div>
</body>
</html>
