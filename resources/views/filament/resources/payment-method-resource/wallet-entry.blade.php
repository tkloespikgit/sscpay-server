<span style="display:block; overflow-wrap:anywhere; font-variant-numeric:tabular-nums">
    {{ $entry['path'] }} · {{ $entry['script'] }}<br>
    {{ __('wallet_import.fingerprint') }} <code>{{ $entry['source_fingerprint'] }}</code><br>
    @foreach ([0, 1] as $index)
        {{ __('crypto.config.recovery_address_'.$index) }} <code>{{ $entry['config']['recovery_address_'.$index] }}</code><br>
    @endforeach
    @isset($entry['config']['contract_address'])
        {{ __('crypto.config.contract_address') }} <code>{{ $entry['config']['contract_address'] }}</code>
    @endisset
</span>
