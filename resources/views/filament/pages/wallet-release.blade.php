<x-filament-panels::page>
    @vite('resources/js/wallet-release.js')

    <div class="wallet-release">
        @if (session('wallet_published'))
            <div role="status" class="wr-success">
                <x-filament::icon icon="heroicon-o-check-circle" />
                {{ __('wallet_release.success', ['version' => session('wallet_published')]) }}
            </div>
        @endif

        <x-filament::section>
            <dl class="wr-facts">
                <div>
                    <dt>{{ __('wallet_release.channel') }}</dt>
                    <dd>
                        <x-filament::badge :color="$channel === 'main' ? 'success' : 'gray'">
                            {{ $channel ? __('wallet_release.'.$channel) : '—' }}
                        </x-filament::badge>
                    </dd>
                </div>
                <div>
                    <dt>{{ __('wallet_release.target') }}</dt>
                    <dd>{{ $version ?? '—' }}</dd>
                </div>
                <div>
                    <dt>{{ __('wallet_release.current') }}</dt>
                    <dd>{{ $current['version'] ?? __('wallet_release.empty') }}</dd>
                </div>
            </dl>
        </x-filament::section>

        <x-filament::section :heading="__('wallet_release.upload')">
            @if (! $version)
                <p role="alert" class="wr-error">{{ __('wallet_release.disabled') }}</p>
            @elseif ($isPublished)
                <p>{{ __('wallet_release.'.($channel === 'dev' ? 'complete_dev' : 'complete')) }}</p>
            @else
                <form data-wallet-release method="post" action="{{ route('filament.admin.wallet.upload') }}"
                      data-version="{{ $version }}" data-messages="{{ json_encode(__('wallet_release.messages')) }}"
                      data-chunk="{{ \App\Services\WalletReleaseUpload::CHUNK_BYTES }}"
                      data-max="{{ \App\Services\WalletArtifactPublisher::MAX_BUNDLE_BYTES }}">
                    @csrf
                    <input type="hidden" name="upload" value="{{ \Illuminate\Support\Str::uuid() }}">
                    <p>{{ __('wallet_release.description') }}</p>
                    <dl class="wr-command">
                        <dt>{{ __('wallet_release.command') }}</dt>
                        <dd><code>npm run release -- {{ $channel }}</code></dd>
                        <dt>{{ __('wallet_release.filename') }}</dt>
                        <dd><code>sscpay-wallet-signed-{{ $version }}.zip</code></dd>
                    </dl>
                    <label class="wr-drop">
                        <x-filament::icon icon="heroicon-o-cloud-arrow-up" />
                        <strong data-name>{{ __('wallet_release.choose') }}</strong>
                        <span data-size>{{ __('wallet_release.limit') }}</span>
                        <input type="file" accept=".zip,application/zip" required aria-label="{{ __('wallet_release.choose') }}">
                    </label>
                    <p>{{ __('wallet_release.verify') }}</p>
                    <progress hidden value="0" max="100" aria-label="{{ __('wallet_release.progress') }}"></progress>
                    <div class="wr-actions">
                        <x-filament::button type="submit" disabled>{{ __('wallet_release.publish') }}</x-filament::button>
                        <button hidden type="button" data-cancel>{{ __('wallet_release.cancel') }}</button>
                        <span role="status" aria-live="polite"></span>
                    </div>
                </form>
            @endif
        </x-filament::section>

        @if ($current)
            <x-filament::section :heading="__('wallet_release.packages')">
                <ul class="wr-files">
                    @foreach ($current['platforms'] as $package)
                        <li>
                            <span>{{ $package['file'] }}</span>
                            <span>{{ number_format($package['bytes'] / 1048576, 1) }} MiB</span>
                            <code>SHA-256 {{ $package['sha256'] }}</code>
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
