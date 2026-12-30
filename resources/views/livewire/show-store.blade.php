<div wire:poll.10s>
    <div class="mb-2 flex items-center gap-2">
        <div class="flex shrink-0 items-center sm:w-24">
            <a class="btn btn-ghost btn-circle btn-sm sm:btn-md" wire:navigate href="{{ route('tracker') }}" aria-label="返回首頁">
                <x-heroicon-o-arrow-uturn-left class="h-5 w-5" />
            </a>
        </div>
        <div class="min-w-0 grow text-left sm:text-center">
            <div class="truncate text-lg font-bold leading-tight sm:text-xl">{{ $store->name }}</div>
            <div class="whitespace-nowrap text-xs tabular-nums text-base-content/60">更新時間: {{ now()->toDateTimeString() }}</div>
        </div>
        <div class="flex shrink-0 items-center justify-end gap-0.5 sm:w-24">
            <x-theme-switcher size="btn-sm sm:btn-md" />
            @if(in_array($store->id, session('liked_stores', [])))
                <button class="btn btn-ghost btn-circle btn-sm sm:btn-md" wire:click="unlike" aria-label="取消置頂">
                    <x-heroicon-s-heart class="h-5 w-5" />
                </button>
            @else
                <button class="btn btn-ghost btn-circle btn-sm sm:btn-md" wire:click="like" aria-label="置頂分店">
                    <x-heroicon-o-heart class="h-5 w-5" />
                </button>
            @endif
        </div>
    </div>

    <div class="card bg-base-100 mb-3" shadow>
        <div class="card-body">
            <a target="_blank" href="https://www.google.com/maps/search/?api=1&query={{ $store->location->latitude }},{{ $store->location->longitude }}">
                <p><x-icon name="o-map" /> {{ $store->address }}</p>
            </a>
        </div>
    </div>
    <x-card title="下一組顧客" class="mb-3" shadow separator>
        @if(!$store->local_ticketing_status && $store->status === \App\Enums\StoreStatus::Open)
        <x-slot:subtitle>
            <x-badge value="已停飛" class="badge-secondary" />
        </x-slot:subtitle>
        @endif
        <div class="flex gap-3">
            @if($store->status === \App\Enums\StoreStatus::Open)
                @forelse($store->store_queue ?? [] as $number)
                    <x-badge :value="$number" class="badge-soft" />
                @empty
                    <x-badge value="無人排隊" class="badge-accent" />
                @endforelse
            @else
                <x-badge value="檔已收" class="badge-soft" />
            @endif
        </div>
    </x-card>

    @if($store->status === \App\Enums\StoreStatus::Open)
        <div class="flex gap-3 mb-3">
            <x-card title="輪候人數" class="basis-1/2" shadow separator>
                @if($store->wait_group > 0)
                    {{ $store->wait_group }}
                @else
                    無人排隊
                @endif
            </x-card>
            <x-card title="輪候時間" class="basis-1/2" shadow separator>
                @if($store->wait_time > 0)
                    大約 {{ $store->wait_time }} 分鐘
                @else
                    無人排隊
                @endif
            </x-card>
        </div>

        <div x-data="notification" class="mb-3">
            @if(isset($this->pushSubscription))
                <x-alert class="alert-info" icon="o-exclamation-triangle">
                    當{{ \App\Models\Store::find($this->pushSubscription->store_id)->name }}差唔多叫到{{ $this->pushSubscription->queue_number }}號就會提你
                    <x-slot:actions>
                        <x-button class="btn-warning btn-sm" label="按此取消" wire:click="cancelSubscription" />
                    </x-slot:actions>
                </x-alert>
            @else
                <x-button class="btn-warning btn-sm" label="叫號提醒" @click="$wire.queueModal = true" />
            @endif
            <x-modal wire:model="queueModal" title="你張飛幾多號？" subtitle="就到個陣提你">
                <x-input x-model.number="queue_number" x-bind:disabled="isRegistering" label="號碼" inline />
                <x-slot:actions>
                    <x-button label="取消" x-bind:disabled="isRegistering" @click="$wire.queueModal = false" />
                    <x-button
                        class="btn-primary"
                        x-bind:disabled="isRegistering"
                        x-bind:aria-busy="isRegistering"
                        x-on:click="requestNotification"
                    >
                        <span x-show="!isRegistering">確認</span>
                        <span x-show="isRegistering" style="display: none" class="flex items-center gap-2">
                            <span class="loading loading-spinner h-5 w-5"></span>
                            登記中…
                        </span>
                    </x-button>
                </x-slot:actions>
            </x-modal>
        </div>
    @endif

    <x-card title="此分店過往排隊人數">
        <x-slot:menu>
            <a wire:navigate href="{{ route('statistic.store', $store) }}" class="btn btn-primary btn-outline btn-xs sm:btn-sm gap-1">
                <x-heroicon-o-chart-bar class="h-4 w-4" />
                深度歷史分析
            </a>
        </x-slot:menu>
        <livewire:statistic.store-wait-groups-by-hour :store="$store" :wait_group="$store->wait_group"></livewire:statistic.store-wait-groups-by-hour>
    </x-card>
</div>

@script
<script>
    document.addEventListener("visibilitychange", () => {
        if(document.visibilityState === "visible") $wire.$refresh();
    });

    Alpine.data('notification', () => {
        return {
            queue_number: null,
            isRegistering: false,

            async requestNotification() {
                if ( ! Number.isInteger(this.queue_number) || this.isRegistering) return;

                this.isRegistering = true;

                try {
                    const permission = await Notification.requestPermission();

                    if (permission !== 'granted') return;

                    const sw = await navigator.serviceWorker.ready;
                    const subscription = await sw.pushManager.subscribe({
                        userVisibleOnly: true,
                        applicationServerKey: "BDTBZSCdaa_airwORtBHlMrKE2HO4QasA1T0ZEONmsrh9qnUVQ7uKCgglVgwLHL46d-J69SscQCr81iNUhsVrMw"
                    });
                    const response = await fetch("/api/push-subscribe", {
                        method: "post",
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            store_id: @js($store->id),
                            queue_number: this.queue_number,
                            session_id: @js(session()->getId()),
                            data: subscription,
                        })
                    });

                    if ( ! response.ok) throw new Error('Notification registration failed.');

                    $wire.queueModal = false;
                    await $wire.$refresh();
                } finally {
                    this.isRegistering = false;
                }
            },
        }
    })
</script>
@endscript
