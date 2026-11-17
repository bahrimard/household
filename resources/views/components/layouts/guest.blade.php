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
<body class="min-h-full bg-gradient-to-br from-brand-50 to-slate-100 text-slate-900 antialiased">
<main class="mx-auto flex min-h-screen max-w-md flex-col justify-center px-4 py-10">
    <a href="/" class="mb-6 flex items-center justify-center gap-2 text-xl font-semibold text-brand-800">
        <img src="/icon.svg" alt="" class="h-9 w-9"> {{ config('app.name') }}
    </a>
    <div class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200">
        @if ($title)<h1 class="mb-4 text-lg font-semibold">{{ $title }}</h1>@endif
        @if (session('status'))<x-ui.alert type="success" class="mb-4">{{ session('status') }}</x-ui.alert>@endif
        {{ $slot }}
    </div>
</main>
</body>
</html>
