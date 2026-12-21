<?php

namespace App\Services\PlatformMonitoring;

use Illuminate\Http\Client\PendingRequest;

enum ExternalMonitorProvider: string
{
    case Healthchecks = 'healthchecks';
    case HetrixTools = 'hetrixtools';

    public function heartbeatPattern(): string
    {
        return match ($this) {
            self::Healthchecks => '~\A(?i:https://(?:hc-ping\.com|hchk\.io)/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\z~',
            self::HetrixTools => '~\Ahttps://sm\.hetrixtools\.net/hb/\?s=[a-zA-Z0-9_-]{1,128}\z~',
        };
    }

    public static function supportedHeartbeatPattern(): string
    {
        return '~'.implode('|', array_map(fn (self $provider): string => trim($provider->heartbeatPattern(), '~'), self::cases())).'~';
    }

    public function dashboardUrl(): string
    {
        return match ($this) {
            self::Healthchecks => 'https://healthchecks.io/',
            self::HetrixTools => 'https://hetrixtools.com/dashboard/',
        };
    }

    public function sendHeartbeat(PendingRequest $http, #[\SensitiveParameter] string $url): bool
    {
        return match ($this) {
            self::Healthchecks => ($response = $http->post($url))->ok() && trim($response->body()) === 'OK',
            self::HetrixTools => $http->head($url)->successful(),
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return [
            self::Healthchecks->value => 'Healthchecks.io',
            self::HetrixTools->value => 'HetrixTools',
        ];
    }
}
