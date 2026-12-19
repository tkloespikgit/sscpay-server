<?php

namespace App\Services\PlatformMonitoring;

use App\Models\PlatformMonitorAlert;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Support\Facades\Cache;

final readonly class ManualAiDiagnosis
{
    public function __construct(
        private OpenAiDiagnosisClient $client,
        private MonitorStore $store,
        private AlertDiagnosis $rules,
    ) {}

    public function analyze(int $alertId): string
    {
        $key = PlatformMonitoringSettings::openAiKey();
        if (blank($key)) {
            return 'not_configured';
        }

        $lock = Cache::lock('platform-monitor:ai-diagnosis:'.$alertId, OpenAiDiagnosisClient::TIMEOUT_SECONDS + 15);
        if (! $lock->get()) {
            return 'busy';
        }

        try {
            $alert = PlatformMonitorAlert::query()->find($alertId);
            if (! $alert || $alert->resolved_at !== null || ! array_key_exists($alert->key, MonitorCatalog::labels())) {
                return 'alert_changed';
            }

            $model = PlatformMonitoringSettings::openAiModel();
            $snapshotAt = now()->toDateTimeString();
            $diagnosis = $this->rules->forAlert($alert, $this->store->readings());
            $evidence = $this->evidence($alert, $diagnosis);
            $result = $this->client->diagnose($key, $model, [
                'language' => app()->getLocale() === 'zh_CN' ? 'Chinese' : 'English',
                'snapshot_at' => $snapshotAt,
                'rule_finding' => $diagnosis['reason'],
                'evidence' => $evidence,
            ]);

            if ($result === null) {
                return 'failed';
            }

            $readingIds = collect($evidence)->filter(fn (array $entry): bool => str_starts_with($entry['id'], 'reading_')
                && in_array($entry['status'], ['healthy', 'warning', 'critical'], true))->pluck('id')->all();
            if (array_intersect($result['evidence_ids'], $readingIds) === []) {
                $result['confidence'] = 'insufficient';
            }

            $updated = PlatformMonitorAlert::query()->whereKey($alertId)->where('version', $alert->version)
                ->whereNull('resolved_at')->toBase()->update(['ai_diagnosis' => json_encode([
                    ...$result,
                    'evidence' => $evidence,
                    'alert_version' => (int) $alert->version,
                    'snapshot_at' => $snapshotAt,
                    'model' => $model,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);

            return $updated > 0 ? 'completed' : 'alert_changed';
        } finally {
            $lock->release();
        }
    }

    /** @return list<array<string, int|string>> */
    private function evidence(PlatformMonitorAlert $alert, array $diagnosis): array
    {
        $details = $alert->details;
        $snapshot = [
            'id' => 'alert',
            'monitor' => $alert->key,
            'status' => $alert->severity,
            'observed_at' => $alert->last_seen_at->toDateTimeString(),
        ];

        foreach (['count', 'seconds', 'waiting', 'running', 'retry', 'wait_seconds', 'run_seconds'] as $field) {
            if (isset($details[$field]) && is_int($details[$field])) {
                $snapshot[$field] = $details[$field];
            }
        }

        $stage = $details['stage'] ?? null;
        if (is_string($stage) && array_key_exists($stage, __('platform_monitoring.stages'))) {
            $snapshot['stage'] = $stage;
        }
        if (isset($details['sampled']) && is_bool($details['sampled'])) {
            $snapshot['count_is_lower_bound'] = (int) $details['sampled'];
        }

        $items = [$snapshot];
        $catalog = MonitorCatalog::labels();
        foreach ($diagnosis['evidence'] as $reading) {
            if (isset($catalog[$reading['key']])) {
                $items[] = [
                    'id' => 'reading_'.count($items),
                    'monitor' => $reading['key'],
                    'status' => $reading['status'],
                    'observed_at' => $reading['time'],
                ];
            }
        }

        return $items;
    }
}
