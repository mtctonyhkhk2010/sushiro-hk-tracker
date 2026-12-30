<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ isset($title) && $title !== '' ? $title.' - 壽記追蹤器' : '壽記追蹤器' }}</title>

    <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
    <link rel="icon" type="image/png" sizes="32x32" href="/favicon-32x32.png">
    <link rel="icon" type="image/png" sizes="16x16" href="/favicon-16x16.png">
    <link rel="manifest" href="/site.webmanifest">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=0, viewport-fit=cover">
    <meta name="theme-color" content="#b02d39" />

    <meta property="og:url"                content="{{ config('app.url') }}" />
    <meta property="og:type"               content="website" />
    <meta property="og:title"              content="{{ isset($title) && $title !== '' ? $title.' - 壽記追蹤器' : '壽記追蹤器' }}" />
    <meta property="og:description"        content="香港壽記排隊情况" />
    <meta property="og:image"              content="/photo/queue.jpg" />

    <script>
        (() => {
            const storageKey = 'sushiro-theme';

            const resolveTheme = () => {
                try {
                    const saved = localStorage.getItem(storageKey);
                    if (saved === 'light' || saved === 'dark') {
                        return saved;
                    }
                } catch {}

                return window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches
                    ? 'dark'
                    : 'light';
            };

            const applyTheme = (theme, persist = false) => {
                const normalized = theme === 'dark' ? 'dark' : 'light';
                document.documentElement.setAttribute('data-theme', normalized);
                document.documentElement.classList.toggle('dark', normalized === 'dark');

                if (persist) {
                    try {
                        localStorage.setItem(storageKey, normalized);
                    } catch {}
                }

                window.dispatchEvent(new CustomEvent('theme-changed', { detail: { theme: normalized } }));
                return normalized;
            };

            window.sushiroTheme = {
                current: () => document.documentElement.classList.contains('dark') ? 'dark' : 'light',
                apply: applyTheme,
                toggle: () => applyTheme(document.documentElement.classList.contains('dark') ? 'light' : 'dark', true),
            };

            applyTheme(resolveTheme(), false);

            document.addEventListener('livewire:navigated', () => {
                applyTheme(resolveTheme(), false);
            });
        })();
    </script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen font-sans antialiased bg-base-200/50 dark:bg-base-200">


    {{-- MAIN --}}
    <x-main full-width>

        {{-- The `$slot` goes here --}}
        <x-slot:content class="!p-3">
            {{ $slot }}
        </x-slot:content>
    </x-main>

    {{--  TOAST area --}}
    <x-toast />
</body>
</html>
