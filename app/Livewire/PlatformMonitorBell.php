<?php

namespace App\Livewire;

use App\Filament\Pages\PlatformMonitoring;
use App\Filament\Resources\CombinedOrders\CombinedOrderResource;
use App\Filament\Resources\OrderDisputeEventResource;
use App\Filament\Resources\OrderResource;
use App\Models\User;
use App\Services\DisputeReplyReadService;
use App\Services\PlatformMonitoring\MonitorCatalog;
use App\Services\PlatformMonitoring\MonitorStore;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Locked;
use Livewire\Component;

class PlatformMonitorBell extends Component
{
    #[Locked]
    public array $seenCritical = [];

    public function mount(MonitorStore $monitors): void
    {
        $this->seenCritical = $this->criticalAlerts($monitors)->modelKeys();
    }

    public function refreshAlerts(MonitorStore $monitors): void
    {
        $alerts = $this->criticalAlerts($monitors);
        $latest = $alerts->first(fn ($alert) => ! in_array($alert->id, $this->seenCritical, true));
        $this->seenCritical = $alerts->modelKeys();
        if ($latest) {
            Notification::make()->danger()->persistent()
                ->title(MonitorCatalog::label($latest->key))
                ->actions([Action::make('open')->label(__('platform_monitoring.details'))
                    ->url(PlatformMonitoring::getUrl(['tab' => 'alerts', 'alert' => $latest->id], panel: 'admin'))])->send();
        }
    }

    private function criticalAlerts(MonitorStore $monitors): Collection
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->is_super_admin || ! $user->status || ! Schema::hasTable('platform_monitor_alerts')) {
            return new Collection;
        }

        return $monitors->unread($user)->where('severity', 'critical')->whereNull('resolved_at')
            ->latest('id')->limit(30)->get();
    }

    public function render(MonitorStore $monitors, DisputeReplyReadService $disputes): View
    {
        $user = auth()->user();
        if (! $user instanceof User || ! $user->is_super_admin || ! $user->status) {
            return view('filament.components.platform-monitor-bell', ['visible' => false]);
        }

        $unread = Schema::hasTable('platform_monitor_alerts') ? $monitors->unread($user) : null;
        $unreadAlertCount = $unread?->count() ?? 0;
        $hasActiveAlerts = $unread !== null && MonitorStore::enabledAlerts()->whereNull('resolved_at')->exists();
        $unreadIds = $unread?->select('platform_monitor_alerts.id');
        $recent = ($hasActiveAlerts || $unreadAlertCount > 0)
            ? MonitorStore::enabledAlerts()->where(fn ($alerts) => $alerts->whereNull('resolved_at')->orWhereIn('id', $unreadIds))
                ->latest('last_seen_at')->latest('id')->limit(5)->get()
            : collect();
        $unreadPreviewIds = $unreadAlertCount > 0 && $recent->isNotEmpty()
            ? $unreadIds->whereKey($recent->modelKeys())->pluck('platform_monitor_alerts.id')->flip()
            : collect();
        $orders = (int) OrderResource::getNavigationBadge();
        $combined = (int) CombinedOrderResource::getNavigationBadge();
        $disputePreview = $disputes->unreadEventPreview($user);

        return view('filament.components.platform-monitor-bell', [
            'visible' => true,
            'count' => $unreadAlertCount + $disputePreview['count'],
            'pending' => $hasActiveAlerts || $orders > 0 || $combined > 0 || $disputePreview['count'] > 0,
            'unreadAlertCount' => $unreadAlertCount,
            'recent' => $recent,
            'unreadPreviewIds' => $unreadPreviewIds,
            'recentDisputes' => $disputePreview['recent'],
            'url' => PlatformMonitoring::getUrl(['tab' => 'alerts'], panel: 'admin'),
            'businessUrl' => PlatformMonitoring::getUrl(['tab' => 'business'], panel: 'admin'),
            'businessItems' => [
                ['label' => __('platform_monitoring.business.crypto'), 'count' => $orders,
                    'color' => 'danger', 'url' => OrderResource::getNavigationBadgeUrl(panel: 'admin')],
                ['label' => __('platform_monitoring.business.combined'), 'count' => $combined,
                    'color' => 'warning', 'url' => CombinedOrderResource::getNavigationBadgeUrl(panel: 'admin')],
                ['label' => __('platform_monitoring.business.disputes'), 'count' => $disputePreview['count'],
                    'color' => 'info', 'url' => OrderDisputeEventResource::getUnreadRepliesUrl(panel: 'admin')],
            ],
        ]);
    }
}
