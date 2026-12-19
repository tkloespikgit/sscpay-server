<?php

namespace App\Services\PlatformMonitoring;

use App\Models\PlatformMonitorAlert;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class MonitorStore
{
    public const READING_MAX_AGE_SECONDS = 180;

    public function observe(string $key, string $status, array $details = [], bool $immediate = false, ?CarbonInterface $at = null, bool $external = false, bool $suppressCriticalDelivery = false, bool $trackAlert = true): void
    {
        $localObservation = $at === null;
        $externalCallback = $external && ! $localObservation;
        $at = ($at ?? now())->avoidMutation()->setTimezone(config('app.timezone'));
        if ($externalCallback) {
            $at = $at->startOfSecond();
        }

        DB::transaction(function () use ($key, $status, $details, $immediate, $at, $external, $externalCallback, $localObservation, $suppressCriticalDelivery, $trackAlert): void {
            $readings = DB::table('platform_monitor_readings');
            $readings->insertOrIgnore(['key' => $key, 'status' => 'unknown', 'details' => '{}']);
            $previous = $readings->where('key', $key)->lockForUpdate()->first();
            if ($previous->observed_at !== null) {
                $previousAt = Carbon::parse($previous->observed_at);
                if ($at->lt($previousAt)) {
                    return;
                }

                if (! $localObservation && $at->eq($previousAt)) {
                    // A recovery wins a timestamp tie, but the outage still belongs in the incident history.
                    if ($externalCallback && $trackAlert && $previous->status === 'healthy' && $status === 'critical') {
                        $this->recordRecoveredOutage($key, $at, $details);
                    }

                    if (! $externalCallback || $previous->status !== 'critical' || $status !== 'healthy') {
                        return;
                    }
                }
            }

            $streak = $previous->status === $status ? $previous->streak + 1 : 1;
            $readings->where('key', $key)->update([
                'status' => $status, 'streak' => $streak, 'details' => json_encode($details, JSON_THROW_ON_ERROR), 'observed_at' => $at,
            ]);

            if (! $trackAlert || ! in_array($status, ['healthy', 'warning', 'critical'], true)) {
                return;
            }

            $alert = PlatformMonitorAlert::query()->where('key', $key)->whereNull('resolved_at')->lockForUpdate()->first();
            if ($status === 'healthy') {
                if ($alert && ($immediate || $streak >= 2)) {
                    $hadCritical = $alert->severity === 'critical';
                    $alert->update([
                        'status' => 'resolved', 'resolved_at' => $at, 'last_seen_at' => $at,
                        'version' => $alert->version + 1,
                        'history' => [...$alert->history, ['event' => 'resolved', 'at' => $at->toIso8601String()]],
                    ]);
                    if ($hadCritical && ! $external) {
                        $this->enqueue($alert, 'resolved', $details);
                    }
                }

                return;
            }

            if (! $alert) {
                if (! $immediate && $streak < 2 && $status === 'warning') {
                    return;
                }
                $alert = PlatformMonitorAlert::query()->create([
                    'key' => $key, 'severity' => $status, 'status' => 'open', 'details' => $details,
                    'history' => [['event' => 'opened', 'at' => $at->toIso8601String()]], 'last_seen_at' => $at,
                ]);
                if ($status === 'critical' && ! $external && ! $suppressCriticalDelivery) {
                    $this->enqueue($alert, 'critical', $details);
                }

                return;
            }

            $escalated = $status === 'critical' && $alert->severity !== 'critical';
            $alert->update([
                'details' => $details, 'last_seen_at' => $at, 'occurrences' => $alert->occurrences + 1,
                'severity' => $escalated ? 'critical' : $alert->severity,
                'version' => $alert->version + (int) $escalated,
                'history' => $escalated ? [...$alert->history, ['event' => 'escalated', 'at' => $at->toIso8601String()]] : $alert->history,
            ]);
            if ($status === 'critical' && ! $external && ! $suppressCriticalDelivery) {
                $this->enqueue($alert, 'critical', $details);
            }
        }, 3);
    }

    private function recordRecoveredOutage(string $key, CarbonInterface $at, array $details): void
    {
        if (PlatformMonitorAlert::query()->where('key', $key)->where('resolved_at', $at)->exists()) {
            return;
        }

        $time = $at->toIso8601String();
        PlatformMonitorAlert::query()->create([
            'key' => $key,
            'severity' => 'critical',
            'status' => 'resolved',
            'details' => $details,
            'history' => [['event' => 'opened', 'at' => $time], ['event' => 'resolved', 'at' => $time]],
            'last_seen_at' => $at,
            'resolved_at' => $at,
            'version' => 2,
        ]);
    }

    public function readings(): Collection
    {
        return DB::table('platform_monitor_readings')->get()->keyBy('key')->map(function (object $reading): object {
            $reading->details = json_decode($reading->details, true, flags: JSON_THROW_ON_ERROR);

            return $reading;
        });
    }

    public static function enabledAlerts(): Builder
    {
        return PlatformMonitorAlert::query()->whereNotIn('key', MonitorCatalog::RETIRED_BACKUP_KEYS)
            ->when(! PaymentStatusDiscrepancies::enabled(),
                fn (Builder $query) => $query->where('key', 'not like', PaymentStatusDiscrepancies::KEY.':%'));
    }

    public function unread(User $user): Builder
    {
        return self::enabledAlerts()->whereNotExists(fn ($query) => $query->selectRaw('1')
            ->from('platform_monitor_alert_reads')->where('user_id', $user->id)
            ->whereColumn('alert_id', 'platform_monitor_alerts.id')
            ->whereColumn('platform_monitor_alert_reads.version', '>=', 'platform_monitor_alerts.version'));
    }

    public function listing(User $user, string $status, string $severity, bool $unread, string $query, string $monitor = ''): LengthAwarePaginator
    {
        $alerts = in_array($status, ['active', 'open', 'assigned'], true) ? self::enabledAlerts() : PlatformMonitorAlert::query();

        return ($unread ? $this->unread($user) : $alerts)
            ->when($status === 'active', fn (Builder $q) => $q->whereNull('resolved_at'))
            ->when(in_array($status, ['open', 'assigned'], true), fn (Builder $q) => $q->where('status', $status)->whereNull('resolved_at'))
            ->when($status === 'resolved', fn (Builder $q) => $q->whereNotNull('resolved_at'))
            ->when(in_array($severity, ['critical', 'warning'], true), fn (Builder $q) => $q->where('severity', $severity))
            ->when($monitor !== '', fn (Builder $q) => $monitor === PaymentStatusDiscrepancies::KEY
                ? $q->where('key', 'like', PaymentStatusDiscrepancies::KEY.':%')
                : $q->whereIn('key', MonitorCatalog::isExternal($monitor) || $monitor === 'backup' ? [$monitor, 'external:'.$monitor] : [$monitor]))
            ->when($query !== '', function (Builder $q) use ($query): void {
                $keys = collect(MonitorCatalog::labels())->filter(fn (string $label, string $key) => str_contains(mb_strtolower($label.' '.$key), mb_strtolower($query)))->keys();
                $q->where(fn (Builder $matches) => $matches->whereIn('key', $keys)
                    ->when($keys->contains(PaymentStatusDiscrepancies::KEY), fn (Builder $payment) => $payment->orWhere('key', 'like', PaymentStatusDiscrepancies::KEY.':%'))
                    ->when(ctype_digit($query), fn (Builder $id) => $id->orWhere('id', (int) $query)));
            })
            ->orderByRaw("CASE WHEN severity = 'critical' THEN 0 ELSE 1 END")->latest('last_seen_at')->latest('id')->paginate(20);
    }

    public function markRead(User $user, PlatformMonitorAlert $alert): void
    {
        DB::transaction(function () use ($user, $alert): void {
            $key = ['user_id' => $user->id, 'alert_id' => $alert->id];
            $reads = DB::table('platform_monitor_alert_reads');
            $reads->insertOrIgnore($key + ['version' => $alert->version]);
            $reads->where($key)->where('version', '<', $alert->version)->update(['version' => $alert->version]);
        }, 3);
    }

    public function claim(int $id, User $user): void
    {
        DB::transaction(function () use ($id, $user): void {
            $alert = PlatformMonitorAlert::query()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($alert->status !== 'open' || in_array($alert->key, MonitorCatalog::RETIRED_BACKUP_KEYS, true)) {
                return;
            }
            $alert->update([
                'status' => 'assigned', 'assignee_id' => $user->id,
                'history' => [...$alert->history, ['event' => 'assigned', 'at' => now()->toIso8601String(), 'user_id' => $user->id]],
            ]);
        }, 3);
    }

    private function enqueue(PlatformMonitorAlert $alert, string $event, array $details): void
    {
        if (! OpsDelivery::configured() || ($event === 'resolved' && ! DB::table('platform_monitor_deliveries')
            ->where('alert_id', $alert->id)->where('event', 'critical')->exists())) {
            return;
        }
        DB::table('platform_monitor_deliveries')->insertOrIgnore([
            'alert_id' => $alert->id, 'event' => $event, 'available_at' => now(),
            'snapshot' => json_encode($details, JSON_THROW_ON_ERROR),
        ]);
    }
}
