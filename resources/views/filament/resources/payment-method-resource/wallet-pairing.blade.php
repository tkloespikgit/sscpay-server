<div
    x-data="{
        payload: '',
        channels: [],
        grant: '',
        copied: null,
        timer: null,
        expires: 0,
        seconds: 0,
        expired: false,
        show({ payload, channels, grant, expiresAt }) {
            this.clear()
            this.payload = payload
            this.channels = channels
            this.grant = grant
            this.expires = Math.min(expiresAt * 1000, Date.now() + 300000)
            this.tick()
            if (this.payload) this.timer = setInterval(() => this.tick(), 1000)
        },
        tick() {
            if (!this.payload) return
            this.seconds = Math.ceil((this.expires - Date.now()) / 1000)
            if (this.seconds <= 0) {
                this.clear()
                this.expired = true
            }
        },
        async copy() {
            this.tick()
            if (!this.payload) return
            const timer = this.timer
            try {
                await navigator.clipboard.writeText(this.payload)
                if (timer === this.timer) this.copied = true
            } catch {
                if (timer !== this.timer) return
                this.$refs.content.select()
                this.copied = false
            }
        },
        clear() {
            clearInterval(this.timer)
            this.timer = null
            this.payload = ''
            this.channels = []
            this.grant = ''
            this.copied = null
            this.expired = false
        },
        destroy() { this.clear() },
    }"
    x-on:wallet-pairing-issued.window="show($event.detail)"
    x-on:visibilitychange.document="tick()"
    x-on:close-modal.window="clear()"
    x-on:modal-closed.window="clear()"
    x-on:pagehide.window="clear()"
    x-on:livewire:navigating.window="clear()"
    x-cloak
    x-show="payload || expired"
>
    <p x-show="expired" role="status">{{ __('wallet_access_ui.expired') }}</p>
    <div x-show="payload" style="font-size:.875rem; line-height:1.6; overflow-wrap:anywhere">
        <div style="margin-bottom:.75rem">
            <strong x-text="grant"></strong>
            <ul style="display:flex; flex-wrap:wrap; gap:.375rem; margin-top:.375rem">
                <template x-for="channel in channels" :key="channel">
                    <li><x-filament::badge><span x-text="channel"></span></x-filament::badge></li>
                </template>
            </ul>
        </div>
        <p>
            {{ __('wallet_access_ui.pairing_site') }}
            <strong style="display:block"><code dir="ltr">{{ $walletOrigin }}</code></strong>
        </p>
        <div style="display:flex; flex-wrap:wrap; align-items:center; gap:.75rem; margin:.75rem 0">
            <x-filament::button type="button" icon="heroicon-o-clipboard-document" x-on:click="copy()">
                {{ __('wallet_access_ui.copy_all') }}
            </x-filament::button>
            <span role="timer" style="font-variant-numeric:tabular-nums">
                {{ __('wallet_access_ui.remaining') }}
                <span x-text="Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0')"></span>
            </span>
        </div>
        <p role="status">
            <span x-show="copied === true">{{ __('wallet_access_ui.copied') }}</span>
            <span x-show="copied === false">{{ __('wallet_access_ui.copy_failed') }}</span>
        </p>
        <label>
            {{ __('wallet_access_ui.copy') }}
            <textarea
                x-ref="content"
                readonly
                autocomplete="off"
                spellcheck="false"
                rows="3"
                dir="ltr"
                style="display:block; width:100%; font-family:monospace; margin:.5rem 0 .75rem; padding:.5rem; border:1px solid currentColor; border-radius:.5rem"
                x-bind:value="payload"
                x-on:click="$el.select()"
            ></textarea>
        </label>
        <x-filament::button type="button" color="gray" x-on:click="clear()">
            {{ __('wallet_access_ui.clear') }}
        </x-filament::button>
    </div>
</div>
