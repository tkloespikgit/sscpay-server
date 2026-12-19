<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($getLivewire()->walletPreview)
        @php($package = json_decode($getLivewire()->walletPreview['json'], true))
        <div wire:key="wallet-package-verified" role="status">
            <strong>{{ __('wallet_import.'.$package['environment']) }}</strong> · {{ $package['exported_at'] }}
            <p>{{ __('wallet_import.verify') }}</p>
        </div>
    @else
        <div wire:key="wallet-package-picker" x-data="{
            busy: false,
            error: '',
            readPackage: {{ file_get_contents(resource_path('js/wallet-package.js')) }},
            async select(input) {
                if (!input.files.length || this.busy) return
                this.busy = true
                this.error = ''
                try {
                    const json = await this.readPackage(input.files[0])
                    this.error = await this.$wire.previewWalletPackage(json) || ''
                } catch {
                    this.error = this.$refs.warning.textContent
                } finally {
                    input.value = ''
                    this.busy = false
                }
            }
        }">
            <input type="file" id="{{ $getId() }}" accept=".json,application/json"
                x-bind:disabled="busy" x-on:change="select($event.target)">
            <span x-show="busy" x-cloak role="status">{{ __('wallet_import.checking') }}</span>
            <span hidden x-ref="warning">{{ __('wallet_import.invalid') }}</span>
            <p role="alert" x-cloak x-show="error" x-text="error"></p>
        </div>
    @endif
</x-dynamic-component>
