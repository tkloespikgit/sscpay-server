<?php

namespace App\Services\PlatformMonitoring;

use App\Models\SystemConfig;
use App\Support\PlatformMonitoringSettings as Settings;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class HealthchecksMonitorSwitch
{
    public const LOCK = 'platform-monitoring:healthchecks-switch';

    public function __construct(private readonly HealthchecksManagement $api) {}

    public function save(SystemConfig $record, bool $enabled, string $field): SystemConfig
    {
        try {
            return Cache::lock(self::LOCK, 90)->block(8, fn (): SystemConfig => $this->apply($record->refresh(), $enabled, $field));
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([$field => __('platform_monitoring.settings.healthchecks_switch_busy')]);
        }
    }

    public function canSend(#[\SensitiveParameter] string $id): bool
    {
        if (! Settings::enabled()) {
            return false;
        }

        $state = $this->state();
        if (! isset($state['manual'][$id])) {
            return true;
        }

        // A normal ping can resume a manually paused check. Wait for its operator to resume it.
        $key = SystemConfig::secret(Settings::HEALTHCHECKS_API_KEY);
        if (! filled($key) || $this->api->status($key, $id) === 'paused') {
            return false;
        }

        unset($state['manual'][$id]);
        $this->store($state);

        return true;
    }

    private function apply(SystemConfig $record, bool $enabled, string $field): SystemConfig
    {
        $state = $this->state();
        $wasEnabled = filter_var($record->config_value, FILTER_VALIDATE_BOOLEAN);
        if ($wasEnabled === $enabled && (! $enabled || $state['owned'] === [])) {
            return $record;
        }

        $checks = $enabled ? $state['owned'] : $this->configuredChecks() + $state['owned'];
        if ($checks !== []) {
            $key = rescue(fn (): ?string => SystemConfig::secret(Settings::HEALTHCHECKS_API_KEY), null, report: false);
            if (! filled($key)) {
                throw ValidationException::withMessages([$field => __('platform_monitoring.settings.healthchecks_key_required', ['monitors' => $this->labels($checks)])]);
            }

            if ($enabled) {
                $failed = $this->resume($key, $state);
                if ($failed !== []) {
                    throw ValidationException::withMessages([$field => __('platform_monitoring.settings.healthchecks_resume_failed', ['monitors' => $this->labels($failed)])]);
                }
            } else {
                $this->pause($key, $checks, $state, $field);
            }
        }

        $record->update(['config_value' => $enabled ? 'true' : 'false']);

        return $record;
    }

    /** @return array<string, string> */
    private function configuredChecks(): array
    {
        $checks = [];
        foreach (['scheduler', ...array_keys(Settings::PIPELINE_PING_URLS)] as $monitor) {
            if (Settings::externalBinding($monitor)['provider'] !== ExternalMonitorProvider::Healthchecks) {
                continue;
            }

            $url = $monitor === 'scheduler' ? Settings::schedulerPingUrl() : Settings::pipelinePingUrl($monitor);
            $id = HealthchecksManagement::checkId($url);
            if ($id !== null) {
                $checks[$id] = $monitor;
            }
        }

        return $checks;
    }

    private function pause(#[\SensitiveParameter] string $key, array $checks, array $state, string $field): void
    {
        foreach ($checks as $id => $monitor) {
            try {
                if ($this->api->status($key, $id) === 'paused') {
                    if (! isset($state['owned'][$id])) {
                        $state['manual'][$id] = $monitor;
                        $this->store($state);
                    }

                    continue;
                }

                unset($state['manual'][$id]);
                // Record the attempt first so a timeout after the remote write can be reconciled.
                $state['owned'][$id] = $monitor;
                $this->store($state);
                $this->api->pause($key, $id);
            } catch (Throwable) {
                $failed = $this->resume($key, $state);
                $message = __('platform_monitoring.settings.healthchecks_pause_failed', ['monitor' => $this->labels([$monitor])]);
                if ($failed !== []) {
                    $message .= ' '.__('platform_monitoring.settings.healthchecks_resume_failed', ['monitors' => $this->labels($failed)]);
                }

                throw ValidationException::withMessages([$field => $message]);
            }
        }
    }

    /** @return list<string> */
    private function resume(#[\SensitiveParameter] string $key, array $state): array
    {
        $failed = [];
        foreach ($state['owned'] as $id => $monitor) {
            try {
                if ($this->api->status($key, $id) === 'paused') {
                    $this->api->resume($key, $id);
                }
                $next = $state;
                unset($next['owned'][$id]);
                $this->store($next);
                $state = $next;
            } catch (Throwable) {
                $failed[] = $monitor;
            }
        }

        return $failed;
    }

    private function labels(array $monitors): string
    {
        return implode(', ', array_map(fn (string $monitor): string => __('platform_monitoring.monitors.'.$monitor), $monitors));
    }

    private function state(): array
    {
        $raw = SystemConfig::secret(Settings::HEALTHCHECKS_PAUSE_STATE);
        $state = $raw === null ? [] : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($state)) {
            throw new RuntimeException('Invalid Healthchecks pause state.');
        }

        return $state + ['manual' => [], 'owned' => []];
    }

    private function store(array $state): void
    {
        SystemConfig::query()->where('config_key', Settings::HEALTHCHECKS_PAUSE_STATE)->firstOrFail()
            ->update(['secret_value' => json_encode($state, JSON_THROW_ON_ERROR)]);
    }
}
