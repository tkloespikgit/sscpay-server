<?php

namespace App\Support;

use App\Models\SystemConfig;
use Carbon\CarbonInterface;

final class PaymentLinkExpiry
{
    public const CONFIG_KEY = 'payment_link.expire_days';

    private const DEFAULT_DAYS = 7;

    public static function createdAfter(): ?CarbonInterface
    {
        $days = self::days();

        return $days === 0 ? null : now()->subDays($days);
    }

    public static function expiresAt(CarbonInterface $createdAt): ?CarbonInterface
    {
        $days = self::days();

        return $days === 0 ? null : $createdAt->copy()->addDays($days);
    }

    private static function days(): int
    {
        return filter_var(SystemConfig::get(self::CONFIG_KEY), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 0, 'default' => self::DEFAULT_DAYS],
        ]);
    }
}
