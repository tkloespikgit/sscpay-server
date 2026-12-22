<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\WalletReleaseService;
use App\Services\WalletReleaseUpload;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Throwable;

class WalletRelease extends Page
{
    protected static bool $isDiscovered = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCloudArrowUp;

    protected string $view = 'filament.pages.wallet-release';

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.platform');
    }

    public static function getNavigationLabel(): string
    {
        return __('wallet_release.title');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return Filament::getCurrentPanel()?->getId() === 'admin'
            && $user instanceof User && $user->is_super_admin && $user->status;
    }

    protected function getViewData(): array
    {
        abort_unless(static::canAccess(), 403);
        $uploads = app(WalletReleaseUpload::class);
        $current = app(WalletReleaseService::class)->current();
        try {
            $version = $uploads->availableVersion();
        } catch (Throwable) {
            $version = null;
        }

        return [
            'channel' => WalletReleaseService::activeChannel(),
            'version' => $version,
            'current' => $current,
            'isPublished' => $version && $uploads->alreadyPublished($current['version'] ?? null, $version),
        ];
    }
}
