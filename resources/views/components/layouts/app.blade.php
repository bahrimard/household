@props(['title' => null, 'wide' => false, 'subtitle' => null, 'back' => null, 'backLabel' => 'Kembali'])
@php
    // Ikon garis 24px (gaya lucide) per kunci menu; modul baru otomatis memakai ikon titik.
    $icons = [
        'dashboard' => 'M3 3h7v9H3zM14 3h7v5h-7zM14 12h7v9h-7zM3 16h7v5H3z',
        'search' => 'm21 21-4.3-4.3M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14Z',
        'household' => 'M3 10.5 12 3l9 7.5V21H3zM9 21v-6h6v6',
        'family' => 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8',
        'finance' => 'M3 7a2 2 0 0 1 2-2h12v4M3 7v11a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2H5a2 2 0 0 1-2-2ZM16 14h2',
        'assets' => 'm21 8-9-5-9 5v8l9 5 9-5ZM3.3 7.5 12 12.5l8.7-5M12 22V12.5',
        'chat' => 'M21 12a8 8 0 0 1-11.6 7.1L3 21l1.9-5.4A8 8 0 1 1 21 12Z',
        'calendar' => 'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2Z',
        'activities' => 'M22 12h-4l-3 9L9 3l-3 9H2',
        'gallery' => 'M5 3h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2ZM9 11a2 2 0 1 0 0-4 2 2 0 0 0 0 4ZM21 15l-5-5L5 21',
        'location' => 'M20 10c0 6-8 12-8 12S4 16 4 10a8 8 0 0 1 16 0ZM12 13a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z',
        'documents' => 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8ZM14 2v6h6M8 13h8M8 17h5',
        'reports' => 'M3 3v18h18M7 16V9M12 16V5M17 16v-4',
        'settings' => 'M4 6h10M18 6h2M4 12h2M10 12h10M4 18h12M14 4v4M8 10v4M18 16v4',
    ];
    $dot = 'M12 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z';
    $userName = auth()->user()->name;
    $initial = mb_strtoupper(mb_substr($userName, 0, 1));
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#0d1016">
    <title>{{ $title ? $title.' · ' : '' }}{{ config('app.name') }}</title>
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="/icon.svg?v=2" type="image/svg+xml">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="app-canvas h-full text-slate-900 antialiased"
      x-data="{
          menu: false,
          desktop: window.matchMedia('(min-width: 1024px)').matches,
          init() {
              const mq = window.matchMedia('(min-width: 1024px)');
              mq.addEventListener('change', e => { this.desktop = e.matches; if (e.matches) this.menu = false; });
          },
          openMenu() { this.menu = true; this.$nextTick(() => this.$refs.closeMenu.focus()); },
          closeMenu() { this.menu = false; this.$nextTick(() => this.$refs.openMenu.focus()); },
      }"
      @keydown.escape.window="if (menu) closeMenu()">
<a href="#main" class="sr-only z-50 rounded-lg bg-white px-4 py-3 font-medium text-brand-700 ring-2 ring-brand-600 focus:not-sr-only focus:fixed focus:left-4 focus:top-4">Lewati ke konten utama</a>

<div class="flex min-h-screen">
    {{-- Sidebar. Saat tertutup di layar kecil, di-inert agar tidak bisa difokus lewat keyboard. --}}
    <aside id="sidebar"
           class="side fixed inset-y-0 left-0 z-30 flex w-72 -translate-x-full transform flex-col transition-transform duration-200 lg:sticky lg:top-0 lg:h-screen lg:w-60 lg:translate-x-0"
           :class="{ 'translate-x-0': menu }"
           :inert="! desktop && ! menu">
        <div class="flex h-16 shrink-0 items-center justify-between gap-2 px-5">
            <a href="{{ route('dashboard') }}" class="flex items-center gap-2.5 rounded-md text-[1.0625rem] font-semibold tracking-tight text-white">
                <img src="/icon.svg?v=2" alt="" class="h-8 w-8 rounded-md"> Household
            </a>
            <button type="button" x-ref="closeMenu" class="inline-flex h-11 w-11 items-center justify-center rounded-md text-zinc-300 hover:bg-white/10 lg:hidden" @click="closeMenu()" aria-label="Tutup menu">
                <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>

        <nav class="flex-1 space-y-0.5 overflow-y-auto px-3 py-2" aria-label="Navigasi utama">
            @foreach (($nav ?? []) as $key => $item)
                @php($active = request()->routeIs($item['match']))
                <a href="{{ route($item['route']) }}" class="side-link" @if ($active) aria-current="page" @endif>
                    <svg class="h-[1.125rem] w-[1.125rem]" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icons[$key] ?? $dot }}"/></svg>
                    {{ $item['label'] }}
                </a>
            @endforeach
        </nav>

        {{-- Pengguna & keluar --}}
        <div class="shrink-0 border-t border-white/[0.07] p-3">
            <div class="flex items-center gap-3 rounded-md p-2">
                <a href="{{ route('account.show') }}" class="flex min-w-0 flex-1 items-center gap-3 rounded-md text-zinc-200 hover:text-white" aria-label="Akun saya: {{ $userName }}">
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-brand-400 to-brand-700 text-sm font-semibold text-white" aria-hidden="true">{{ $initial }}</span>
                    <span class="min-w-0 truncate text-sm font-medium">{{ $userName }}</span>
                </a>
                <form method="POST" action="{{ route('logout') }}">@csrf
                    <button class="inline-flex h-10 w-10 items-center justify-center rounded-md text-zinc-400 hover:bg-white/10 hover:text-white" aria-label="Keluar" title="Keluar">
                        <svg class="h-[1.125rem] w-[1.125rem]" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>
                    </button>
                </form>
            </div>
        </div>
    </aside>
    <div class="fixed inset-0 z-20 bg-zinc-950/60 backdrop-blur-[2px] lg:hidden" x-show="menu" x-transition.opacity @click="closeMenu()" aria-hidden="true" x-cloak></div>

    <div class="flex min-w-0 flex-1 flex-col">
        <header class="sticky top-0 z-10 flex h-14 items-center gap-3 border-b border-zinc-200/80 bg-white/75 px-4 backdrop-blur-md md:px-8">
            <button type="button" x-ref="openMenu" class="inline-flex h-11 w-11 items-center justify-center rounded-md text-zinc-700 hover:bg-zinc-100 lg:hidden" @click="openMenu()"
                    aria-label="Buka menu" aria-controls="sidebar" :aria-expanded="menu.toString()">
                <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h10"/></svg>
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

            <div class="ml-auto flex items-center gap-1 text-sm">
                @isset($headerExtra){{ $headerExtra }}@endisset
                @if (isset($unreadNotifications) && Route::has('notifications.index'))
                    <a href="{{ route('notifications.index') }}" class="relative inline-flex h-11 w-11 items-center justify-center rounded-md text-zinc-700 hover:bg-zinc-100" aria-label="Notifikasi{{ $unreadNotifications ? ', '.$unreadNotifications.' belum dibaca' : '' }}">
                        <svg class="h-[1.375rem] w-[1.375rem]" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M15 17h5l-1.4-1.4A2 2 0 0 1 18 14.2V11a6 6 0 1 0-12 0v3.2a2 2 0 0 1-.6 1.4L4 17h5m6 0a3 3 0 1 1-6 0"/></svg>
                        @if ($unreadNotifications > 0)<span class="absolute right-1 top-1 min-w-[1.125rem] rounded-full bg-brand-600 px-1 text-center text-[0.6875rem] font-semibold leading-[1.125rem] text-white ring-2 ring-white" aria-hidden="true">{{ $unreadNotifications > 99 ? '99+' : $unreadNotifications }}</span>@endif
                    </a>
                @endif
            </div>
        </header>

        <main id="main" tabindex="-1" class="mx-auto w-full {{ $wide ? 'max-w-7xl' : 'max-w-5xl' }} flex-1 space-y-6 p-4 focus:outline-none md:px-8 md:py-10">
            @if ($title || isset($actions))
                <div class="page-head">
                    <div class="min-w-0">
                        @if ($back)<a href="{{ $back }}" class="page-back"><x-ui.icon name="chevron-left" size="h-4 w-4" /> {{ $backLabel }}</a>@endif
                        @if ($title)<h1 class="text-[1.625rem] font-semibold leading-tight tracking-tight text-zinc-950 md:text-[2rem]">{{ $title }}</h1>@endif
                        @if ($subtitle)<p class="mt-1 text-sm text-zinc-600 md:text-base">{{ $subtitle }}</p>@endif
                    </div>
                    @isset($actions)<div class="page-actions">{{ $actions }}</div>@endisset
                </div>
            @endif
            @if (session('status'))<x-ui.alert type="success">{{ session('status') }}</x-ui.alert>@endif
            @if ($errors->any() && ! $errors->has('code'))
                {{-- Pelanggaran aturan bisnis (kunci "domain") berupa satu pesan utuh; selebihnya daftar isian yang salah. --}}
                @if ($errors->count() === 1 && $errors->has('domain'))
                    <x-ui.alert type="error">{{ $errors->first('domain') }}</x-ui.alert>
                @else
                    <x-ui.alert type="error">
                        <p class="font-medium">Ada isian yang perlu diperbaiki:</p>
                        <ul class="mt-1 list-inside list-disc">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
                    </x-ui.alert>
                @endif
            @endif
            {{ $slot }}
        </main>
    </div>
</div>
<div id="live-status" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
</body>
</html>
