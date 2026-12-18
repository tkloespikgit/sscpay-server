<?php

namespace App\Filament\Support;

use Filament\Navigation\NavigationItem;

trait HasOrderStatusBadgeLink
{
    /** @return array<NavigationItem> */
    public static function getNavigationItems(): array
    {
        $items = parent::getNavigationItems();
        if (static::class !== self::class) {
            return $items;
        }

        foreach ($items as $item) {
            // 角标会移出原菜单链接，侧栏刷新时须连同菜单项一起重新挂载。
            $item->extraAttributes(['wire:replace.self' => true], merge: true);
            $count = $item->getBadge();
            if ($count === null) {
                continue;
            }

            $tooltip = trans_choice(self::NAVIGATION_BADGE_TOOLTIP, (int) $count);

            $item->badgeTooltip($tooltip)->extraAttributes([
                'data-order-status-url' => static::getNavigationBadgeUrl(),
                'data-order-status-label' => e($tooltip),
                'x-init' => 'window.configureOrderStatusNavigation($el)',
            ], merge: true);
        }

        return $items;
    }

    public static function getNavigationBadgeUrl(?string $panel = null): string
    {
        return static::getUrl('index', [
            'filters' => ['status' => ['values' => [self::NAVIGATION_BADGE_STATUS]]],
        ], panel: $panel);
    }
}
