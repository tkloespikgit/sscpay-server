<x-filament-panels::page>
    @vite('resources/css/wallet-tutorial.css')
    <section
        class="wt"
        x-data="{
            paths: @js($paths),
            labels: @js($labels),
            titles: @js($titles),
            asset: 'trc20',
            screen: 'download',
            comparing: false,
            get chapters() { return this.paths[this.asset] },
            get pages() { return Object.values(this.chapters).flat() },
            get page() { return this.pages.indexOf(this.screen) },
            get next() { return this.pages[(this.page + 1) % this.pages.length] },
            get sweep() { return this.chapters.manual.find(key => key !== 'source' && key !== 'main-access') },
            fullSize: false,
            restore() {
                const [first, step] = location.hash.slice(1).split('/')
                this.asset = Object.hasOwn(this.paths, first) ? first : 'trc20'
                const target = step ?? first
                this.screen = this.pages.includes(target) ? target : 'download'
            },
            jumpTo(asset, step) {
                if (!this.paths[asset] || !Object.values(this.paths[asset]).flat().includes(step)) return
                this.asset = asset
                this.go(step)
            },
            choose(asset) {
                this.asset = asset
                let step = this.screen
                if (!this.pages.includes(step)) {
                    const preview = asset + '-preview'
                    step = ['btc-preview', 'ltc-preview'].includes(step) && ['btc', 'ltc'].includes(asset)
                        ? preview : this.sweep
                }
                this.go(step, false)
            },
            go(step, focusStep = true) {
                if (!this.pages.includes(step)) return
                this.screen = step
                history.replaceState(history.state, '', '#' + this.asset + '/' + step)
                if (!focusStep) return
                this.comparing = false
                this.$nextTick(() => {
                    const reader = this.$refs.reader
                    const top = reader.getBoundingClientRect().top
                    if (top < 60 || top > window.innerHeight * 0.55) reader.scrollIntoView()
                })
            },
            enlarge(shot) {
                this.fullSize = false
                this.$refs.enlarged.style.setProperty('--natural-width', shot.querySelector('img').naturalWidth + 'px')
                this.$refs.enlarged.replaceChildren(shot.cloneNode(true))
                this.$refs.viewer.showModal()
                this.$refs.canvas.scrollTo(0, 0)
            },
        }"
        x-init="restore()"
        x-on:hashchange.window="restore()"
    >
        <div class="wt-notice">
            <x-filament::icon icon="heroicon-o-shield-check" />
            <p><strong>{{ __('wallet_tutorial.test') }}</strong> {{ __('wallet_tutorial.notice') }}</p>
        </div>

        <nav class="wt-routes" aria-label="{{ __('wallet_tutorial.quick') }}">
            @foreach (['trc20' => 'trx', 'erc20' => 'erc20-revoke'] as $asset => $target)
                <button type="button" x-on:click="jumpTo('{{ $asset }}', '{{ $target }}')"
                    x-bind:aria-current="screen === '{{ $target }}' ? 'step' : null">
                    {{ __('wallet_tutorial.quick_'.$asset) }}
                    <x-filament::icon icon="heroicon-m-arrow-right" />
                </button>
            @endforeach
            @foreach (__('wallet_tutorial.routes') as $target => $label)
                <button type="button" x-on:click="go('{{ $target }}')" x-bind:aria-current="screen === '{{ $target }}' ? 'step' : null">
                    {{ $label }}
                    <x-filament::icon icon="heroicon-m-arrow-right" />
                </button>
            @endforeach
        </nav>

        <div class="wt-assets">
            <div class="wt-options" role="group" aria-label="{{ __('wallet_tutorial.asset') }}">
                <strong>{{ __('wallet_tutorial.asset') }}</strong>
                @foreach ($assets as $code => $settings)
                    <button type="button" data-asset="{{ $code }}" x-bind:aria-pressed="asset === '{{ $code }}'"
                        x-on:click="choose('{{ $code }}')">{{ $settings['label'] }}</button>
                @endforeach
            </div>
            <button type="button" class="wt-toggle" aria-controls="wt-fee-table"
                x-bind:aria-expanded="comparing" x-on:click="comparing = !comparing">
                {{ __('wallet_tutorial.compare') }}
                <x-filament::icon icon="heroicon-m-chevron-down" />
            </button>
            <div class="wt-compare" x-cloak x-show="comparing">
                <table id="wt-fee-table" aria-label="{{ __('wallet_tutorial.compare') }}">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('wallet_tutorial.asset') }}</th>
                            <th scope="col">{{ __('wallet_tutorial.cost') }}</th>
                            <th scope="col">{{ __('wallet_tutorial.method') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($assets as $code => $settings)
                            <tr x-bind:class="{ 'wt-active': asset === '{{ $code }}' }">
                                <th scope="row">{{ $settings['label'] }}<small>{{ $settings['network'] }}</small></th>
                                <td>{{ __('wallet_tutorial.fees.'.$code.'.cost') }}</td>
                                <td>{{ __('wallet_tutorial.fees.'.$code.'.method') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="wt-fee" aria-live="polite">
                @foreach ($assets as $code => $settings)
                    <p x-show="asset === '{{ $code }}'" @if (! $loop->first) x-cloak @endif>
                        <strong>{{ __('wallet_tutorial.fee_example') }} · {{ $settings['network'] }}</strong> · {{ __('wallet_tutorial.fees.'.$code.'.cost') }}
                    </p>
                @endforeach
                <button type="button" x-on:click="go(chapters.manual[0])">
                    {{ __('wallet_tutorial.jump') }}
                    <x-filament::icon icon="heroicon-m-arrow-right" />
                </button>
            </div>
        </div>

        <nav class="wt-chapters" aria-label="{{ __('wallet_tutorial.navigation') }}">
            @foreach (__('wallet_tutorial.chapters') as $chapter => $label)
                <button type="button" x-on:click="go(chapters.{{ $chapter }}[0])"
                    x-bind:aria-current="chapters.{{ $chapter }}.includes(screen) ? 'step' : null">
                    <span>{{ $loop->iteration }}</span>
                    {{ $label }}
                </button>
            @endforeach
        </nav>

        <div class="wt-reader" x-ref="reader">
            <div class="wt-tools">
                <label class="wt-select">
                    <x-filament::icon icon="heroicon-o-list-bullet" />
                    <select aria-label="{{ __('wallet_tutorial.step') }}" x-on:change="go($event.target.value)">
                        <template x-for="(key, index) in pages" :key="asset + '/' + key">
                            <option x-bind:value="key" x-bind:selected="screen === key"
                                x-text="String(index + 1).padStart(2, '0') + ' · ' + titles[key]"></option>
                        </template>
                    </select>
                    <x-filament::icon icon="heroicon-m-chevron-down" />
                </label>
                <div class="wt-paging">
                    <button type="button" x-bind:disabled="page === 0" x-on:click="go(pages[page - 1])" aria-label="{{ __('wallet_tutorial.previous') }}">
                        <x-filament::icon icon="heroicon-m-chevron-left" />
                        <span>{{ __('wallet_tutorial.previous') }}</span>
                    </button>
                    <output><b x-text="page + 1">1</b> / <span x-text="pages.length"></span></output>
                    <button type="button" x-on:click="go(next)">
                        <span x-show="page < pages.length - 1">{{ __('wallet_tutorial.next') }}</span>
                        <span x-cloak x-show="page === pages.length - 1">{{ __('wallet_tutorial.reset') }}</span>
                        <x-filament::icon icon="heroicon-m-chevron-right" />
                    </button>
                </div>
            </div>

            <div class="wt-progress" aria-hidden="true">
                <span x-bind:style="{width: ((page + 1) / pages.length * 100) + '%'}"></span>
            </div>

            @foreach ($screens as $key => [$surface, $width, $height, $rects])
                @php($step = __('wallet_tutorial.steps.'.$key))
                @php($assetImage = in_array($key, ['asset', 'connections', 'target'], true))
                <article class="wt-step" x-show="screen === '{{ $key }}'" @if (! $loop->first) x-cloak @endif
                    aria-labelledby="wt-{{ $key }}" data-screen="{{ $key }}">
                    <div class="wt-visual">
                        <div class="wt-label">
                            @if (in_array($key, ['menu', 'web-pair', 'agent-pair', 'settings', 'pair', 'pair-review', 'sync', 'device', 'list', 'main-access'], true))
                                <strong>{{ __('wallet_tutorial.main') }}</strong>
                            @elseif ($assetImage || in_array($key, $sweepSteps, true))
                                <strong x-text="labels[asset]"></strong>
                            @endif
                            <x-filament::icon :icon="$surface === 'desktop' ? 'heroicon-o-computer-desktop' : 'heroicon-o-globe-alt'" />
                            {{ __('wallet_tutorial.'.$surface) }} · {{ __('wallet_tutorial.sample') }}
                            @if (str_starts_with($key, 'utxo-'))
                                · {{ __('wallet_tutorial.btc_sample') }}
                            @elseif (in_array($key, ['local-scan', 'local-results'], true))
                                · {{ __('wallet_tutorial.btc_scan') }}
                            @elseif (in_array($key, ['detail', 'verify', 'check'], true))
                                · {{ __('wallet_tutorial.trc_sample') }}
                            @endif
                        </div>
                        <button type="button" class="wt-enlarge" x-on:click="enlarge($el.querySelector('.wt-shot'))"
                            aria-haspopup="dialog" aria-label="{{ __('wallet_tutorial.zoom').' · '.$step['title'] }}">
                            <span class="wt-shot" dir="ltr" style="--ratio: {{ $width / $height }}">
                                <img src="{{ asset('images/wallet-tutorial/'.$key.'.png') }}"
                                    @if ($assetImage)
                                        x-bind:src="@js(asset('images/wallet-tutorial/'.$key)) + (asset === 'trc20' ? '' : '-' + asset) + '.png'"
                                    @endif
                                    alt="{{ $step['title'] }}" width="{{ $width }}" height="{{ $height }}"
                                    loading="{{ $loop->first ? 'eager' : 'lazy' }}">
                                @foreach ($rects as $rect)
                                    <span class="wt-mark" data-pin="{{ $rect[4] ?? 'left' }}" aria-hidden="true"
                                        style="left:{{ 100 * $rect[0] / $width }}%;top:{{ 100 * $rect[1] / $height }}%;width:{{ 100 * $rect[2] / $width }}%;height:{{ 100 * $rect[3] / $height }}%">
                                        <b>{{ $loop->iteration }}</b>
                                    </span>
                                @endforeach
                            </span>
                            <span class="wt-caption">
                                <x-filament::icon icon="heroicon-o-magnifying-glass-plus" />
                                {{ __('wallet_tutorial.zoom') }}
                            </span>
                        </button>
                    </div>
                    <div class="wt-instructions">
                        <h2 id="wt-{{ $key }}">{{ $step['title'] }}</h2>
                        <ol>
                            @foreach ($step['instructions'] as $action => $detail)
                                <li>
                                    <b aria-hidden="true">{{ $loop->iteration }}</b>
                                    <div><strong>{{ $action }}</strong><p>{{ $detail }}</p></div>
                                </li>
                            @endforeach
                        </ol>
                        <div class="wt-tip">
                            <x-filament::icon icon="heroicon-o-light-bulb" />
                            <p>{{ $step['tip'] }}</p>
                        </div>
                        @if ($key === 'download')
                            <details class="wt-install">
                                <summary>{{ __('wallet_tutorial.install') }}</summary>
                                @foreach (__('wallet_tutorial.platforms') as $platform => $instructions)
                                    <p><strong>{{ $platform }}</strong> · {{ $instructions }}</p>
                                @endforeach
                            </details>
                        @endif
                        @if ($key === 'menu')
                            @foreach (['settings' => 'test_pair', 'agent-pair' => 'agent_pair'] as $target => $label)
                                <button type="button" class="wt-skip" x-on:click="go('{{ $target }}')">
                                    {{ __('wallet_tutorial.'.$label) }}
                                    <x-filament::icon icon="heroicon-m-arrow-right" />
                                </button>
                            @endforeach
                        @elseif (in_array($key, ['local-results', 'detail', 'check'], true))
                            <button type="button" class="wt-skip" x-on:click="go(chapters.manual[0])">
                                {{ __('wallet_tutorial.jump') }}
                                <x-filament::icon icon="heroicon-m-arrow-right" />
                            </button>
                        @elseif ($key === 'source')
                            <button type="button" class="wt-skip" x-on:click="go(sweep)">
                                {{ __('wallet_tutorial.test_sweep') }}
                                <x-filament::icon icon="heroicon-m-arrow-right" />
                            </button>
                        @endif
                        @if (isset($shortcuts[$key]))
                            <button type="button" class="wt-skip" x-on:click="go('{{ $shortcuts[$key] }}')">
                                {{ $step['skip'] }}
                                <x-filament::icon icon="heroicon-m-arrow-right" />
                            </button>
                        @endif
                        <button type="button" class="wt-continue" x-on:click="go(next)">
                            @if ($key === 'locked')
                                {{ __('wallet_tutorial.reset') }}
                            @else
                                {{ __('wallet_tutorial.next') }} · <span x-text="titles[next]"></span>
                            @endif
                            <x-filament::icon icon="heroicon-m-arrow-right" />
                        </button>
                    </div>
                </article>
            @endforeach
        </div>

        <div class="wt-context">
            <div><strong>{{ __('wallet_tutorial.scope') }}</strong><p>{{ $custody }}</p></div>
            <div><strong>{{ __('wallet_tutorial.budget') }}</strong><p>{{ __('wallet_tutorial.budget_hint') }}</p></div>
        </div>

        <dialog class="wt-viewer" x-ref="viewer" aria-label="{{ __('wallet_tutorial.zoom') }}"
            x-on:click.self="$refs.viewer.close()" x-on:keydown.escape.stop="$refs.viewer.close()">
            <div class="wt-bar">
                <button type="button" x-on:click="fullSize = !fullSize" x-bind:aria-pressed="fullSize">
                    <x-filament::icon icon="heroicon-o-arrows-pointing-out" />
                    <span x-show="!fullSize">{{ __('wallet_tutorial.actual') }}</span>
                    <span x-show="fullSize">{{ __('wallet_tutorial.fit') }}</span>
                </button>
                <button type="button" autofocus x-on:click="$refs.viewer.close()">
                    <x-filament::icon icon="heroicon-m-x-mark" /> {{ __('wallet_tutorial.close') }}
                </button>
            </div>
            <div class="wt-canvas" x-ref="canvas" tabindex="0">
                <div x-ref="enlarged" x-bind:class="{ 'wt-actual': fullSize }"></div>
            </div>
        </dialog>
    </section>
</x-filament-panels::page>
