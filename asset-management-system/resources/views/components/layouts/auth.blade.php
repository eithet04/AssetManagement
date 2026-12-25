{{--
    The shell for pages shown outside the signed-in app: sign in, password reset,
    error pages and the "no department assigned" page. Same tokens as the app,
    so light and dark mode match it.

    <x-layouts.auth title="Sign in">...card content...</x-layouts.auth>
--}}
@props([
    'title',
])

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#efedea">
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}">
    <title>{{ $title }} · Axora</title>
    <script>try { if (localStorage.getItem('axora-theme') === 'dark') { document.documentElement.dataset.theme = 'dark'; } } catch (error) {}</script>
    @fonts
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="auth-body">
    <header class="auth-top">
        <a class="auth-brand" href="{{ route('about') }}" aria-label="About Axora">
            <x-logo />
            <span class="auth-brand-name">Axora</span>
        </a>
        <div class="auth-top-actions">
            <button class="app-icon-button" type="button" data-theme-toggle aria-label="Switch to dark mode" aria-pressed="false" title="Switch to dark mode">
                <x-icon name="moon" data-theme-icon="moon" />
                <x-icon name="sun" data-theme-icon="sun" />
            </button>
        </div>
    </header>

    <main @class(['auth-main', 'auth-main-split' => isset($intro)]) id="main-content">
        @isset($intro)
            <div class="auth-intro">{{ $intro }}</div>
        @endisset
        <section {{ $attributes->merge(['class' => 'auth-card']) }}>
            {{ $slot }}
        </section>
    </main>
</body>
</html>
