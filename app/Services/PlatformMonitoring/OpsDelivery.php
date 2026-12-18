<?php

namespace App\Services\PlatformMonitoring;

use App\Filament\Pages\PlatformMonitoring;
use App\Models\PlatformMonitorAlert;
use App\Services\TelegramBotClient;
use App\Support\PlatformMonitoringSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OpsDelivery
{
    public const MAX_ATTEMPTS = 10;

    public function __construct(private readonly TelegramBotClient $telegram) {}

    public static function configured(): bool
    {
        return PlatformMonitoringSettings::telegramDestination() !== null;
    }

    public function deliver(): bool
    {
        $destination = PlatformMonitoringSettings::telegramDestination();
        if ($destination === null) {
            return false;
        }

        $outbox = DB::table('platform_monitor_deliveries');
        $healthy = true;
        $entries = (clone $outbox)->whereNull('sent_at')->where('available_at', '<=', now())->where('attempts', '<', self::MAX_ATTEMPTS)
            ->whereIn('alert_id', MonitorStore::enabledAlerts()->select('id'))
            ->whereNotExists(fn ($critical) => $critical->selectRaw('1')
                ->from('platform_monitor_deliveries as critical')
                ->whereColumn('critical.alert_id', 'platform_monitor_deliveries.alert_id')
                ->where('platform_monitor_deliveries.event', 'resolved')
                ->where('critical.event', 'critical')->whereNull('critical.sent_at')
                ->where(fn ($pending) => $pending->where('critical.attempts', '<', self::MAX_ATTEMPTS)
                    ->orWhere('critical.available_at', '>', now())))
            ->orderBy('id')->limit(5)->get();
        foreach ($entries as $entry) {
            $claimed = (clone $outbox)->where('id', $entry->id)->whereNull('sent_at')->where('available_at', '<=', now())
                ->where('attempts', $entry->attempts)
                ->update(['attempts' => $entry->attempts + 1, 'available_at' => now()->addMinutes(min(30, 2 ** $entry->attempts))]);
            if (! $claimed) {
                continue;
            }

            try {
                $alert = PlatformMonitorAlert::query()->findOrFail($entry->alert_id);
                $details = json_decode($entry->snapshot, true, flags: JSON_THROW_ON_ERROR);
                $message = __('platform_monitoring.telegram_message', [
                    'state' => __('platform_monitoring.states.'.$entry->event),
                    'monitor' => MonitorCatalog::label($alert->key),
                    'id' => $alert->id,
                    'count' => $details['count'] ?? '—',
                    'minutes' => isset($details['seconds']) ? intdiv($details['seconds'], 60) : '—',
                    'stage' => __('platform_monitoring.stages.'.($details['stage'] ?? 'business')),
                ]);
                if (in_array($alert->key, [ExchangeRateReadings::FETCH, ExchangeRateReadings::FRESHNESS], true)) {
                    $message = __('platform_monitoring.exchange_telegram', [
                        'state' => __('platform_monitoring.states.'.$entry->event),
                        'monitor' => MonitorCatalog::label($alert->key),
                        'id' => $alert->id,
                        'currencies' => implode(', ', $details['currency_codes']) ?: __('platform_monitoring.exchange_none'),
                        'updated_at' => $details['last_exchange_update'] ?? '—',
                    ]);
                }
                if (MonitorCatalog::isPaymentDiscrepancy($alert->key)) {
                    $message = __('platform_monitoring.payment_discrepancy.telegram', [
                        'state' => __('platform_monitoring.states.'.$entry->event),
                        'channel' => $details['channel'],
                        'count' => $details['count'],
                        'url' => PlatformMonitoring::getUrl(['tab' => 'alerts', 'state' => 'all', 'query' => $alert->id], panel: 'admin'),
                    ]);
                }
                $this->telegram->call($destination['token'], 'sendMessage', [
                    'chat_id' => $destination['chat_id'], 'text' => $message,
                ]);
                (clone $outbox)->where('id', $entry->id)->update(['sent_at' => now(), 'failure_reason' => null]);
            } catch (Throwable $exception) {
                $healthy = false;
                $reason = match ($exception->getMessage()) {
                    'Telegram connection failed.' => 'connection',
                    'Telegram API request failed.' => 'rejected',
                    default => 'internal',
                };
                (clone $outbox)->where('id', $entry->id)->whereNull('sent_at')
                    ->where('attempts', $entry->attempts + 1)->update(['failure_reason' => $reason]);
                Log::warning('Platform monitoring notification delivery failed.', ['alert_id' => $entry->alert_id]);
            }
        }

        return $healthy && ! (clone $outbox)->whereNull('sent_at')
            ->where(fn ($delivery) => $delivery->whereNotNull('failure_reason')->orWhere('attempts', '>=', self::MAX_ATTEMPTS))
            ->whereIn('alert_id', MonitorStore::enabledAlerts()->select('id'))->exists();
    }
}
