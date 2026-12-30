@props(['size' => 'btn-sm sm:btn-md'])

<button
    type="button"
    x-data="{
        dark: document.documentElement.classList.contains('dark'),
        init() {
            this._onTheme = (e) => {
                this.dark = (e.detail?.theme ?? (document.documentElement.classList.contains('dark') ? 'dark' : 'light')) === 'dark';
            };
            window.addEventListener('theme-changed', this._onTheme);
        },
        destroy() {
            if (this._onTheme) {
                window.removeEventListener('theme-changed', this._onTheme);
            }
        },
        toggle() {
            if (window.sushiroTheme) {
                this.dark = window.sushiroTheme.toggle() === 'dark';
            }
        }
    }"
    x-on:click="toggle()"
    x-bind:aria-label="dark ? '切換淺色模式' : '切換深色模式'"
    x-bind:title="dark ? '切換淺色模式' : '切換深色模式'"
    {{ $attributes->merge(['class' => "btn btn-ghost btn-circle {$size}"]) }}
    data-testid="theme-toggle"
>
    <x-heroicon-o-sun x-show="dark" x-cloak class="h-5 w-5" />
    <x-heroicon-o-moon x-show="!dark" x-cloak class="h-5 w-5" />
</button>
