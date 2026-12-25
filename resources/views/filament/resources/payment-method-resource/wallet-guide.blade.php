<div style="display:grid; gap:1rem; line-height:1.6; overflow-wrap:anywhere" class="text-sm">
    <div>
        <x-filament::badge color="warning" style="width:fit-content">
            {{ __($dev ? 'wallet_access_ui.guide.dev_status' : 'wallet_access_ui.guide.status') }}
        </x-filament::badge>
        <p style="margin-top:.5rem">{{ $custody }}</p>
    </div>

    <x-filament::section compact :heading="__('wallet_access_ui.guide.stop_title')">
        {{ __('wallet_access_ui.guide.stop') }}
    </x-filament::section>

    <x-filament::section compact :heading="__($dev ? 'wallet_access_ui.guide.release.dev_title' : 'wallet_access_ui.guide.release.title')">
        <p role="status">{{ __('wallet_access_ui.guide.release.state.'.$buildStatus) }}</p>
        @if ($release === null)
            {{ __('wallet_access_ui.guide.release.empty') }}
        @else
            <p class="font-semibold">{{ __('wallet_access_ui.guide.release.version', ['version' => $release['version']]) }}</p>
            <p>{{ __('wallet_access_ui.guide.release.verify') }}</p>
            @unless ($dev)
                <p>{{ __('wallet_access_ui.guide.release.update') }}</p>
            @endunless
            @foreach (['win32-x64' => 'Windows x64', 'darwin-arm64' => 'macOS (Apple Silicon)', 'linux-x64' => 'Linux x64'] as $platform => $label)
                <div style="margin-top:1rem">
                    @if (isset($release['platforms'][$platform]))
                        @php
                            $package = $release['platforms'][$platform];
                            $parameters = ['version' => $release['version'], 'platform' => $platform];
                        @endphp
                        <div style="display:flex; flex-wrap:wrap; align-items:center; gap:.75rem">
                            <x-filament::button
                                tag="a" size="sm" icon="heroicon-m-arrow-down-tray" download
                                :spa-mode="false"
                                :href="$panel->route('wallet.download', $parameters + ['part' => 'archive'])"
                            >
                                {{ __('wallet_access_ui.guide.release.archive', ['platform' => $label]) }}
                            </x-filament::button>
                            <span>{{ Illuminate\Support\Number::fileSize($package['bytes'], precision: 1) }}</span>
                            @foreach (['manifest', 'signature'] as $part)
                                <x-filament::link
                                    download :spa-mode="false"
                                    :aria-label="$label.' '.__('wallet_access_ui.guide.release.'.$part)"
                                    :href="$panel->route('wallet.download', $parameters + ['part' => $part])"
                                >
                                    {{ __('wallet_access_ui.guide.release.'.$part) }}
                                </x-filament::link>
                            @endforeach
                        </div>
                        <code dir="ltr" class="text-xs">SHA-256 {{ $package['sha256'] }}</code>
                        @if ($platform === 'win32-x64')
                            <p>{{ __('wallet_access_ui.guide.release.windows_verify') }}</p>
                            <details style="margin-top:.5rem">
                                <summary class="font-semibold" style="cursor:pointer">{{ __('wallet_access_ui.guide.release.windows_check') }}</summary>
                                <p>{{ __('wallet_access_ui.guide.release.windows_commands') }}</p>
                                <pre dir="ltr" class="text-xs" style="white-space:pre-wrap; overflow-wrap:anywhere; margin:.5rem 0"><code>$file = '.\{{ $package['file'] }}'
(Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash
$cert = (Get-AuthenticodeSignature -LiteralPath $file).SignerCertificate
(Get-FileHash -InputStream ([IO.MemoryStream]::new($cert.GetRawCertData())) -Algorithm SHA256).Hash</code></pre>
                                <p>{{ __('wallet_access_ui.guide.release.windows_compare') }}</p>
                            </details>
                        @elseif ($platform === 'darwin-arm64')
                            <p>{{ __('wallet_access_ui.guide.release.macos_verify') }}</p>
                            <p>{{ __('wallet_access_ui.guide.release.macos_upgrade') }}</p>
                            <p>{{ __($dev ? 'wallet_access_ui.guide.release.dev_macos_install' : 'wallet_access_ui.guide.release.macos_install') }}</p>
                        @endif
                    @else
                        {{ __('wallet_access_ui.guide.release.unavailable', ['platform' => $label]) }}
                    @endif
                </div>
            @endforeach
        @endif
    </x-filament::section>

    <p>{{ __('wallet_access_ui.guide.walkthrough') }}</p>
    <ol role="list" style="display:grid; gap:1rem">
        @foreach (__('wallet_access_ui.guide.steps') as $key => $step)
            <li>
                <h3 class="font-semibold">{{ $loop->iteration }}. {{ $step['title'] }}</h3>
                <p>{{ $dev && $key === 'verify' ? __('wallet_access_ui.guide.release.dev_verify') : $step['body'] }}</p>
                @if ($key === 'verify')
                    <code dir="ltr">npm run verify:release -- &lt;archive&gt; &lt;trusted-ed25519-public.pem&gt; &lt;expected-version&gt;</code>
                @elseif ($key === 'nodes')
                    <figure style="margin-top:.75rem">
                        <img
                            src="{{ asset('images/wallet-tutorial/overview.png') }}"
                            alt="{{ __('wallet_access_ui.guide.screenshot_alt') }}"
                            style="display:block; width:100%; height:auto"
                            loading="lazy"
                        >
                        <figcaption class="text-xs" style="margin-top:.5rem">{{ __('wallet_access_ui.guide.screenshot') }}</figcaption>
                    </figure>
                @endif
            </li>
        @endforeach
    </ol>
</div>
