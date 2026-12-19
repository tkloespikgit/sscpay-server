<?php

namespace App\Services\PlatformMonitoring;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class HealthchecksManagement
{
    public static function checkId(#[\SensitiveParameter] ?string $url): ?string
    {
        if (! is_string($url) || ! preg_match(ExternalMonitorProvider::Healthchecks->heartbeatPattern(), $url)) {
            return null;
        }

        return strtolower(substr($url, -36));
    }

    public function status(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $id): string
    {
        return $this->request($key, $id);
    }

    public function pause(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $id): void
    {
        if ($this->request($key, $id, '/pause') !== 'paused') {
            throw new RuntimeException('Healthchecks did not confirm the pause.');
        }
    }

    public function resume(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $id): void
    {
        if ($this->request($key, $id, '/resume') !== 'new') {
            throw new RuntimeException('Healthchecks did not confirm the resume.');
        }
    }

    private function request(#[\SensitiveParameter] string $key, #[\SensitiveParameter] string $id, string $action = ''): string
    {
        $url = 'https://healthchecks.io/api/v3/checks/'.$id.$action;
        $http = Http::connectTimeout(1)->timeout(2)->withoutRedirecting()->acceptJson()->withHeader('X-Api-Key', $key);
        $response = $action === '' ? $http->get($url) : $http->withBody('', 'application/json')->post($url);
        $status = $response->json('status');
        if (! $response->ok() || $response->json('uuid') !== $id
            || ! in_array($status, ['new', 'up', 'grace', 'late', 'down', 'paused'], true)) {
            throw new RuntimeException('Healthchecks Management API rejected the request.');
        }

        return $status;
    }
}
