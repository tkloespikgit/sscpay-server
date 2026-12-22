<div
    x-data="{
        payload: '',
        timer: null,
        show(value) {
            this.clear()
            this.payload = value
            this.timer = setTimeout(() => this.clear(), 300000)
        },
        clear() {
            clearTimeout(this.timer)
            this.payload = ''
        },
        destroy() { this.clear() },
    }"
    x-on:wallet-pairing-issued.window="show($event.detail.payload)"
    x-on:close-modal.window="clear()"
    x-on:modal-closed.window="clear()"
    x-on:pagehide.window="clear()"
    x-on:livewire:navigating.window="clear()"
    x-cloak
    x-show="payload"
>
    <p>{{ __('wallet_access_ui.pairing_site') }}</p>
    <p><strong class="break-all font-mono">{{ $walletOrigin }}</strong></p>
    <label>
        {{ __('wallet_access_ui.copy') }}
        <textarea
            readonly
            autocomplete="off"
            spellcheck="false"
            rows="6"
            class="w-full font-mono text-sm"
            x-bind:value="payload"
            x-on:click="$el.select()"
        ></textarea>
    </label>
    <x-filament::button type="button" color="gray" x-on:click="clear()">
        {{ __('wallet_access_ui.clear') }}
    </x-filament::button>
</div>
