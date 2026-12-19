<?php

namespace App\Support;

use App\Models\SystemConfig;
use App\Models\TelegramBot;
use App\Services\PlatformMonitoring\ExternalMonitorProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PlatformMonitoringSettings
{
    public const ENABLED = 'platform_monitoring.enabled';

    public const SCHEDULER_PING_URL = 'platform_monitoring.scheduler_ping_url';

    public const HEALTHCHECKS_TOKEN = 'platform_monitoring.healthchecks_token';

    public const HEALTHCHECKS_API_KEY = 'platform_monitoring.healthchecks_api_key';

    public const HEALTHCHECKS_PAUSE_STATE = 'platform_monitoring.healthchecks_pause_state';

    public const HETRIXTOOLS_TOKEN = 'platform_monitoring.hetrixtools_token';

    public const EXTERNAL_PROVIDERS = [
        'website' => 'platform_monitoring.website_provider',
        'scheduler' => 'platform_monitoring.scheduler_provider',
        'collector' => 'platform_monitoring.collector_provider',
        'ops-delivery' => 'platform_monitoring.ops_delivery_provider',
    ];

    public const HETRIXTOOLS_MONITOR_ID_PATTERN = '~\A[A-Za-z0-9]{32}\z~';

    public const BACKUP_PING_URL = 'platform_monitoring.backup_ping_url';

    public const PIPELINE_PING_URLS = [
        'collector' => 'platform_monitoring.collector_ping_url',
        'ops-delivery' => 'platform_monitoring.ops_delivery_ping_url',
    ];

    public const QUEUE_PING_URLS = [
        'notifications' => 'platform_monitoring.notifications_ping_url',
        'payment-links' => 'platform_monitoring.payment_links_ping_url',
        'default' => 'platform_monitoring.default_queue_ping_url',
        'low' => 'platform_monitoring.low_queue_ping_url',
    ];

    public const TELEGRAM_BOT_TOKEN = 'platform_monitoring.telegram_bot_token';

    public const TELEGRAM_CHAT_ID = 'platform_monitoring.telegram_chat_id';

    public const TELEGRAM_GROUP_BINDING = 'platform_monitoring.telegram_group_binding';

    public const OPENAI_API_KEY = 'platform_monitoring.openai_api_key';

    public const OPENAI_MODEL = 'platform_monitoring.openai_model';

    public const DEFAULT_OPENAI_MODEL = 'gpt-6.1-terra';

    public const TOKEN_MIN_LENGTH = 32;

    public static function enabled(): bool
    {
        try {
            return SystemConfig::getBool(self::ENABLED);
        } catch (Throwable) {
            Log::warning('Platform monitoring settings could not be read.');

            return false;
        }
    }

    public static function schedulerPingUrl(): ?string
    {
        $url = SystemConfig::get(self::SCHEDULER_PING_URL);

        return is_string($url) && $url !== '' ? $url : null;
    }

    public static function externalToken(ExternalMonitorProvider $provider = ExternalMonitorProvider::Healthchecks): ?string
    {
        return SystemConfig::secret(match ($provider) {
            ExternalMonitorProvider::Healthchecks => self::HEALTHCHECKS_TOKEN,
            ExternalMonitorProvider::HetrixTools => self::HETRIXTOOLS_TOKEN,
        });
    }

    public static function isExternalToken(?string $key): bool
    {
        return in_array($key, [self::HEALTHCHECKS_TOKEN, self::HETRIXTOOLS_TOKEN], true);
    }

    /** @return array{provider: ExternalMonitorProvider, monitor_id: ?string} */
    public static function decodeExternalBinding(?string $value): array
    {
        $data = json_decode($value ?? '', true);
        $rawProvider = $data['provider'] ?? null;
        $id = $data['monitor_id'] ?? null;

        return [
            'provider' => is_string($rawProvider)
                ? ExternalMonitorProvider::tryFrom($rawProvider) ?? ExternalMonitorProvider::Healthchecks
                : ExternalMonitorProvider::Healthchecks,
            'monitor_id' => is_string($id) && preg_match(self::HETRIXTOOLS_MONITOR_ID_PATTERN, $id) ? $id : null,
        ];
    }

    /** @return array{provider: ExternalMonitorProvider, monitor_id: ?string} */
    public static function externalBinding(string $monitor): array
    {
        $key = self::EXTERNAL_PROVIDERS[$monitor] ?? null;

        return self::decodeExternalBinding($key === null ? null : SystemConfig::get($key));
    }

    public static function hetrixToolsMonitor(string $id): ?string
    {
        $matches = [];
        foreach (self::EXTERNAL_PROVIDERS as $monitor => $key) {
            $binding = self::decodeExternalBinding(SystemConfig::get($key));
            if ($binding['provider'] === ExternalMonitorProvider::HetrixTools && $binding['monitor_id'] === $id) {
                $matches[] = $monitor;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    public static function openAiKey(): ?string
    {
        try {
            return SystemConfig::secret(self::OPENAI_API_KEY);
        } catch (Throwable) {
            return null;
        }
    }

    public static function openAiModel(): string
    {
        return SystemConfig::get(self::OPENAI_MODEL) ?: self::DEFAULT_OPENAI_MODEL;
    }

    /** @return array{token: string, chat_id: string}|null */
    public static function telegramDestination(): ?array
    {
        try {
            $selection = SystemConfig::get(self::TELEGRAM_GROUP_BINDING);
            if (filled($selection)) {
                $bot = self::telegramGroupBinding($selection);

                return $bot ? ['token' => $bot->effectiveToken(), 'chat_id' => $bot->chat_id] : null;
            }

            $chatId = SystemConfig::get(self::TELEGRAM_CHAT_ID);
            $token = filled($chatId) ? SystemConfig::secret(self::TELEGRAM_BOT_TOKEN) : null;

            return filled($token) ? ['token' => $token, 'chat_id' => (string) $chatId] : null;
        } catch (Throwable) {
            Log::warning('Platform monitoring Telegram settings could not be read.');

            return null;
        }
    }

    /** @return array<string, string> */
    public static function telegramGroupOptions(): array
    {
        return self::eligibleTelegramGroups()->with('user:id,name')->orderBy('chat_title')->orderBy('id')->get()
            ->filter(fn (TelegramBot $bot): bool => rescue($bot->isUsable(...), false, report: false))
            ->mapWithKeys(fn (TelegramBot $bot): array => [
                $bot->id.':'.$bot->chat_id => implode(' · ', array_filter([$bot->chat_title, $bot->chat_id, $bot->user?->name])),
            ])->all();
    }

    public static function telegramGroupBinding(string $selection): ?TelegramBot
    {
        if (! preg_match('/\A([1-9][0-9]{0,18}):(-[1-9][0-9]{0,18})\z/', $selection, $match)) {
            return null;
        }

        $bot = self::eligibleTelegramGroups()->whereKey($match[1])->where('chat_id', $match[2])->first();

        return $bot && rescue($bot->isUsable(...), false, report: false) ? $bot : null;
    }

    /** @return Builder<TelegramBot> */
    private static function eligibleTelegramGroups(): Builder
    {
        return TelegramBot::query()->whereNull('merchant_id')->where('is_enabled', true)
            ->whereIn('chat_type', ['group', 'supergroup'])
            ->where('chat_id', 'like', '-%')
            ->whereHas('user', fn (Builder $query) => $query->whereNull('merchant_id')
                ->where('is_super_admin', true)->where('status', true));
    }

    public static function isPlainPingUrl(?string $key): bool
    {
        return in_array($key, [self::SCHEDULER_PING_URL, ...self::QUEUE_PING_URLS, ...self::PIPELINE_PING_URLS], true);
    }

    public static function pipelinePingUrl(string $monitor): ?string
    {
        return self::plainPingUrl(self::PIPELINE_PING_URLS[$monitor]);
    }

    public static function queuePingUrl(string $queue): ?string
    {
        $key = self::QUEUE_PING_URLS[$queue] ?? null;

        $url = $key === null ? null : self::plainPingUrl($key);

        return $url !== null && preg_match(ExternalMonitorProvider::Healthchecks->heartbeatPattern(), $url) ? $url : null;
    }

    private static function plainPingUrl(string $key): ?string
    {
        try {
            $url = SystemConfig::get($key);

            return is_string($url) && $url !== '' ? $url : null;
        } catch (Throwable) {
            Log::warning('A platform monitoring heartbeat setting could not be read.', ['setting' => $key]);

            return null;
        }
    }
}
