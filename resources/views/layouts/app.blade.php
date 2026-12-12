<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" data-theme="{{ $theme ?? 'dark' }}" data-accent="{{ $accent ?? 'teal' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="{{ $theme ?? 'dark' }}">
    <meta name="theme-color" content="{{ ($theme ?? 'dark') === 'light' ? '#f6f7f6' : '#16221f' }}">
    <title>{{ $title ?? 'TRACE' }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body>
    <a class="skip-link" href="#main">{{ __('auth-ui.skip_content') }}</a>
    @hasSection('content')
        @yield('content')
    @else
        {{ $slot }}
    @endif
    @livewireScripts
</body>
</html>
