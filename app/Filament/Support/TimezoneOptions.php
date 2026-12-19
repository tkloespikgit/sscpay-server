<?php

namespace App\Filament\Support;

use DateTimeZone;

final class TimezoneOptions
{
    /** @return array<string, string> */
    public static function all(): array
    {
        $zones = DateTimeZone::listIdentifiers();

        // PHP 默认列表省略了系统默认值和历史记录使用的 PRC 别名。
        return array_combine($zones, $zones) + ['PRC' => 'PRC'];
    }
}
