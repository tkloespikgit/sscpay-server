<section class="platform-monitor-diagnosis" aria-labelledby="platform-monitor-ai-title">
    <div class="platform-monitor-alert-toolbar-actions platform-monitor-links" style="margin-inline-start: 0; justify-content: space-between">
        <h3 id="platform-monitor-ai-title">{{ __($scope.'ai.title') }}</h3>
        @if ($aiDiagnosisConfigured)
            <x-filament::button size="sm" color="gray" wire:click="analyzeAlertWithAi"
                wire:loading.attr="disabled" wire:target="analyzeAlertWithAi">
                {{ __($scope.($selected->ai_diagnosis ? 'ai.rerun' : 'ai.run')) }}
            </x-filament::button>
        @elseif (! $selected->resolved_at)
            <x-filament::link :href="$configurationUrl">{{ __($scope.'ai.configure') }}</x-filament::link>
        @endif
    </div>

    <p role="status" class="platform-monitor-sub" wire:loading wire:target="analyzeAlertWithAi">
        {{ __($scope.'ai.running') }}
    </p>
    @if ($aiDiagnosisOutcome && $aiDiagnosisOutcome !== 'completed')
        <p role="status" class="platform-monitor-source-note">{{ __($scope.'ai.outcomes.'.$aiDiagnosisOutcome) }}</p>
    @endif

    @if ($selected->ai_diagnosis)
        @php
            $result = $selected->ai_diagnosis;
            $historical = $selected->resolved_at !== null || $result['alert_version'] !== (int) $selected->version
                || \Illuminate\Support\Carbon::parse($result['snapshot_at'])->lt(now()->subSeconds(\App\Services\PlatformMonitoring\MonitorStore::READING_MAX_AGE_SECONDS));
        @endphp
        <div class="platform-monitor-links">
            <x-filament::badge :color="$result['confidence'] === 'possible' ? 'warning' : 'gray'">
                {{ __($scope.'ai.confidence.'.$result['confidence']) }}
            </x-filament::badge>
            @if ($historical)
                <x-filament::badge color="gray">{{ __($scope.'ai.historical') }}</x-filament::badge>
            @endif
            <span class="platform-monitor-sub">{{ __($scope.'ai.snapshot', ['time' => $result['snapshot_at']]) }} · {{ $result['model'] }}</span>
        </div>
        <p class="platform-monitor-diagnosis-cause">{{ $result['summary'] }}</p>
        <p class="platform-monitor-diagnosis-next"><strong>{{ __($scope.'diagnosis.next') }}</strong> {{ $result['next_step'] }}</p>
        <details>
            <summary>{{ __($scope.'diagnosis.evidence') }}</summary>
            <ul class="platform-monitor-diagnosis-evidence">
                @foreach ($result['evidence'] as $entry)
                    @if (in_array($entry['id'], $result['evidence_ids'], true))
                        <li>
                            <span>{{ \App\Services\PlatformMonitoring\MonitorCatalog::label($entry['monitor']) }}
                                · {{ __($scope.(str_starts_with($entry['monitor'], 'external:') ? 'external' : 'local')) }}</span>
                            <x-filament::badge :color="$color($entry['status'])">{{ __($scope.'states.'.$entry['status']) }}</x-filament::badge>
                            <time class="platform-monitor-sub">{{ $entry['observed_at'] }}</time>
                            @if (isset($entry['count']))
                                <span class="platform-monitor-sub">{{ __($scope.'summary_count', ['count' => $entry['count'].(! empty($entry['count_is_lower_bound']) ? '+' : '')]) }}</span>
                            @endif
                        </li>
                    @endif
                @endforeach
            </ul>
        </details>
    @else
        <p class="platform-monitor-sub">{{ __($scope.($selected->resolved_at ? 'ai.no_history' : ($aiDiagnosisConfigured ? 'ai.manual_only' : 'ai.outcomes.not_configured'))) }}</p>
    @endif
</section>
