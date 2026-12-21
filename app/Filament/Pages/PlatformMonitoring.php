<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ChargebackAlerts\ChargebackAlertResource;
use App\Filament\Resources\OrderDisputeEventResource;
use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Models\PlatformMonitorAlert;
use App\Models\User;
use App\Services\DisputeReplyReadService;
use App\Services\PlatformMonitoring\AlertDiagnosis;
use App\Services\PlatformMonitoring\AlertOrderImpact;
use App\Services\PlatformMonitoring\ExchangeRateReadings;
use App\Services\PlatformMonitoring\ExternalMonitorProvider;
use App\Services\PlatformMonitoring\ManualAiDiagnosis;
use App\Services\PlatformMonitoring\MonitorCatalog;
use App\Services\PlatformMonitoring\MonitorStore;
use App\Services\PlatformMonitoring\OpsDelivery;
use App\Services\PlatformMonitoring\PaymentStatusDiscrepancies;
use App\Support\PlatformMonitoringSettings;
use DomainException;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\WithPagination;

class PlatformMonitoring extends Page
{
    use WithPagination;

    protected static bool $isDiscovered = false;

    protected string $view = 'filament.pages.platform-monitoring';

    #[Url]
    public string $tab = 'overview';

    #[Url(as: 'state')]
    public string $status = 'active';

    public ?string $severity = null;

    #[Url]
    public string $query = '';

    #[Url]
    public string $monitor = '';

    public string $overviewFilter = '';

    public bool $showUnconfiguredExternal = false;

    public string $queueFilter = '';

    #[Url(as: 'queue')]
    public ?string $queueName = null;

    public bool $deliveryFailedOnly = false;

    public bool $unreadOnly = false;

    #[Locked]
    public ?int $selectedAlert = null;

    #[Locked]
    public int $impactPage = 1;

    #[Locked]
    public ?string $aiDiagnosisOutcome = null;

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.platform');
    }

    public static function getNavigationIcon(): HtmlString
    {
        return new HtmlString(<<<'SVG'
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="100%" height="100%" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="4" y="4" width="16" height="16" rx="2"/>
                <path d="M8 16v-4m4 4V8m4 8v-6"/>
            </svg>
            SVG);
    }

    public static function getNavigationLabel(): string
    {
        return __('platform_monitoring.title');
    }

    public function getTitle(): string
    {
        return static::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return Filament::getCurrentPanel()?->getId() === 'admin'
            && $user instanceof User
            && $user->is_super_admin
            && $user->status;
    }

    public function mount(MonitorStore $store): void
    {
        abort_unless(static::canAccess(), 403);
        if ($this->tab === 'alerts' && request()->integer('alert') > 0) {
            $this->openAlert(request()->integer('alert'), $store);
        }
    }

    public function hydrate(): void
    {
        $this->viewer();
    }

    public function selectTab(string $tab): void
    {
        $this->viewer();
        if (in_array($tab, ['overview', 'queues', 'alerts', 'business', 'delivery'], true)) {
            $this->tab = $tab;
            $this->selectedAlert = null;
            $this->impactPage = 1;
            $this->aiDiagnosisOutcome = null;
            $this->resetPage();
        }
    }

    public function updated(string $property): void
    {
        if ($property === 'deliveryFailedOnly') {
            $this->resetPage('deliveryPage');
        }

        if (in_array($property, ['status', 'severity', 'query', 'monitor', 'unreadOnly'], true)) {
            $this->resetPage();
        }
    }

    public function refreshMonitoring(): void
    {
        $this->viewer();
    }

    public static function queueUrlForMonitor(string $monitor): ?string
    {
        [$kind, $queue, $job] = array_pad(explode(':', Str::after($monitor, 'external:'), 3), 3, null);
        if (! isset(MonitorCatalog::QUEUES[$queue]) || ! in_array($kind, ['queue', 'worker'], true)) {
            return null;
        }

        $target = in_array($job, MonitorCatalog::QUEUES[$queue], true) ? $queue.'-'.$job : $queue;

        return static::getUrl(['tab' => 'queues', 'queue' => $queue]).'#queue-'.$target;
    }

    public function queueFilterForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('queueName')
                ->label(__('platform_monitoring.queue_name'))
                ->hiddenLabel()
                ->placeholder(__('platform_monitoring.all_queues'))
                ->options(collect(array_keys(MonitorCatalog::QUEUES))->mapWithKeys(
                    fn (string $queue): array => [$queue => $queue.' · '.__('platform_monitoring.queue_labels.'.$queue)],
                )->all())
                ->native(false)
                ->live(),
        ]);
    }

    public function alertSeverityForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('severity')
                ->label(__('platform_monitoring.severity'))
                ->hiddenLabel()
                ->placeholder(__('platform_monitoring.severity').' · '.__('platform_monitoring.all'))
                ->options([
                    'critical' => __('platform_monitoring.states.critical'),
                    'warning' => __('platform_monitoring.states.warning'),
                ])
                ->native(false)
                ->live(),
        ]);
    }

    public function resetAlertFilters(): void
    {
        $this->viewer();
        $this->reset('status', 'severity', 'query', 'monitor', 'unreadOnly');
        $this->resetPage();
    }

    public function openAlert(int $id, MonitorStore $store): void
    {
        $user = $this->viewer();
        $alert = PlatformMonitorAlert::query()->findOrFail($id);
        $store->markRead($user, $alert);
        $this->selectedAlert = $alert->id;
        $this->impactPage = 1;
        $this->aiDiagnosisOutcome = null;
    }

    public function selectImpactPage(int $page): void
    {
        $this->viewer();
        abort_if($this->selectedAlert === null, 404);

        $this->impactPage = max(1, $page);
    }

    public function analyzeAlertWithAi(ManualAiDiagnosis $diagnosis): void
    {
        $this->viewer();
        abort_if($this->selectedAlert === null, 404);

        $this->aiDiagnosisOutcome = $diagnosis->analyze($this->selectedAlert);
    }

    public function claimAlert(int $id, MonitorStore $store): void
    {
        $store->claim($id, $this->viewer());
    }

    public function closeAlert(): void
    {
        $this->viewer();
        $this->selectedAlert = null;
        $this->impactPage = 1;
        $this->aiDiagnosisOutcome = null;
    }

    public function markPageRead(MonitorStore $store): void
    {
        $user = $this->viewer();
        foreach ($store->listing($user, $this->status, $this->severity ?? '', $this->unreadOnly, $this->search(), $this->monitorFilter()) as $alert) {
            $store->markRead($user, $alert);
        }
    }

    protected function getViewData(): array
    {
        $user = $this->viewer();
        $store = app(MonitorStore::class);
        $tab = in_array($this->tab, ['overview', 'queues', 'alerts', 'business', 'delivery'], true) ? $this->tab : 'overview';
        $selected = $this->selectedAlert ? PlatformMonitorAlert::query()->with('assignee:id,name')->find($this->selectedAlert) : null;
        $readings = in_array($tab, ['overview', 'queues'], true) || ($selected && $selected->resolved_at === null)
            ? $store->readings()
            : collect();
        $externalSettings = $tab === 'overview' ? $this->externalSettings() : [];
        $priority = array_flip(['critical', 'warning', 'attention', 'stale', 'unknown', 'awaiting', 'unconfigured', 'healthy']);
        $summary = $tab === 'overview' ? collect(array_merge(...array_values(MonitorCatalog::overviewGroups())))
            ->mapWithKeys(fn ($key) => [$key => $this->overviewReading($key, $readings, $externalSettings[$key] ?? 'unconfigured')])
            ->sortBy(fn (array $reading): int => $priority[$reading['status']] ?? count($priority)) : collect();
        $statusGroup = fn (array $reading): string => match ($reading['status']) {
            'attention' => 'warning',
            'stale', 'unknown', 'awaiting' => 'unavailable',
            default => $reading['status'],
        };
        $queueReadings = $tab === 'queues' ? collect(MonitorCatalog::QUEUES)
            ->map(fn (array $jobs, string $queue) => collect($jobs)
                ->mapWithKeys(fn (string $job) => [$job => $this->reading($readings->get('queue:'.$queue.':'.$job), expires: true)])) : collect();
        $queueCounts = $queueReadings->map(fn (Collection $jobs) => $jobs->countBy($statusGroup));
        $selectedQueue = array_key_exists($this->queueName ?? '', MonitorCatalog::QUEUES) ? $this->queueName : '';
        $monitorFilter = $this->monitorFilter();
        $alerts = $tab === 'alerts' ? $store->listing($user, $this->status, $this->severity ?? '', $this->unreadOnly, $this->search(), $monitorFilter) : null;
        $showNotificationTabs = in_array($tab, ['alerts', 'business'], true);
        $businessItems = $showNotificationTabs ? $this->businessItems($user) : [];

        return [
            'activeTab' => $tab,
            'summary' => $this->overviewFilter === '' ? $summary : $summary->filter(fn (array $reading): bool => $statusGroup($reading) === $this->overviewFilter),
            'summaryCounts' => $summary->countBy($statusGroup),
            'overviewActivity' => $tab === 'overview' ? $this->overviewActivity($summary) : null,
            'queueReadings' => ($selectedQueue === '' ? $queueReadings : $queueReadings->only($selectedQueue))->map(fn (Collection $jobs): Collection => match ($this->queueFilter) {
                'abnormal' => $jobs->filter(fn (array $reading): bool => in_array($statusGroup($reading), ['critical', 'warning'], true)),
                'unavailable' => $jobs->filter(fn (array $reading): bool => $statusGroup($reading) === 'unavailable'),
                default => $jobs,
            }),
            'queueCounts' => $queueCounts,
            'monitorFilter' => $monitorFilter,
            'alerts' => $alerts,
            'unreadIds' => $alerts ? $store->unread($user)->whereKey($alerts->getCollection()->modelKeys())->pluck('id')->flip() : collect(),
            'selected' => $selected,
            'diagnosis' => $selected ? app(AlertDiagnosis::class)->forAlert($selected, $readings) : null,
            'orderImpact' => $selected ? app(AlertOrderImpact::class)->forAlert($selected, $user, $this->impactPage) : null,
            'paymentDiscrepancies' => $selected && MonitorCatalog::isPaymentDiscrepancy($selected->key)
                ? app(PaymentStatusDiscrepancies::class)->ordersFor($selected, $this->impactPage) : null,
            'aiDiagnosisConfigured' => $selected && $selected->resolved_at === null && filled(PlatformMonitoringSettings::openAiKey()),
            'selectedDeliveries' => $selected ? DB::table('platform_monitor_deliveries')->where('alert_id', $selected->id)
                ->orderBy('id')->get(['id', 'event', 'attempts', 'sent_at', 'available_at', 'failure_reason']) : collect(),
            'activeAlertCount' => $showNotificationTabs ? MonitorStore::enabledAlerts()->whereNull('resolved_at')->count() : 0,
            'businessItems' => $businessItems,
            'businessTodoCount' => array_sum(array_column($businessItems, 'count')),
            'deliveryConfigured' => $tab === 'delivery' && OpsDelivery::configured(),
            'deliveries' => $tab === 'delivery' ? DB::table('platform_monitor_deliveries')
                ->join('platform_monitor_alerts', 'platform_monitor_alerts.id', '=', 'platform_monitor_deliveries.alert_id')
                ->when($this->deliveryFailedOnly, fn ($query) => $query
                    ->whereNull('platform_monitor_deliveries.sent_at')
                    ->where('platform_monitor_deliveries.attempts', '>=', OpsDelivery::MAX_ATTEMPTS))
                ->latest('platform_monitor_deliveries.id')
                ->paginate(20, [
                    'platform_monitor_deliveries.id', 'platform_monitor_deliveries.alert_id', 'platform_monitor_deliveries.event',
                    'platform_monitor_deliveries.attempts', 'platform_monitor_deliveries.failure_reason',
                    'platform_monitor_deliveries.sent_at', 'platform_monitor_deliveries.available_at',
                    'platform_monitor_alerts.key', 'platform_monitor_alerts.status as alert_status',
                ], 'deliveryPage') : null,
        ];
    }

    private function overviewActivity(Collection $summary): array
    {
        $active = MonitorStore::enabledAlerts()->whereNull('resolved_at');
        $activeCount = $active->count();
        $local = $summary->pluck('local')->filter();
        $external = $summary->pluck('external')->filter();

        return [
            'count' => $activeCount,
            'alerts' => $activeCount > 0
                ? $active->orderByRaw("CASE WHEN severity = 'critical' THEN 0 ELSE 1 END")->latest('last_seen_at')->latest('id')->limit(3)->get()
                : MonitorStore::enabledAlerts()->whereNotNull('resolved_at')->latest('resolved_at')->limit(1)->get(),
            'lastLocal' => $summary->get('collector')['local']['time'] ?? null,
            'collectionStatus' => $summary->get('collector')['local']['status'] ?? 'awaiting',
            'externalCritical' => $external->where('status', 'critical')->count(),
            'schedulerStale' => $summary->get('scheduler')['local']['status'] === 'stale' && $local->where('status', 'stale')->count() > 1,
        ];
    }

    private function overviewReading(string $key, Collection $readings, string $externalMissing): array
    {
        $local = $key === 'website' ? null : $this->reading(
            $readings->get($key),
            expires: $key !== ExchangeRateReadings::FETCH,
        );
        $external = MonitorCatalog::isExternal($key)
            ? $this->reading($readings->get('external:'.$key), missing: $externalMissing)
            : null;
        $states = [$local['status'] ?? null, $external['status'] ?? null];
        $status = match (true) {
            in_array('critical', $states, true) => 'critical',
            in_array('warning', $states, true) => 'warning',
            default => $local['status'] ?? $external['status'],
        };

        return ['status' => $status, 'local' => $local, 'external' => $external];
    }

    private function reading(?object $value, bool $expires = false, string $missing = 'awaiting'): array
    {
        $time = $value?->observed_at;
        $status = match (true) {
            $time === null => $missing,
            $expires && Carbon::parse($time)->lt(now()->subSeconds(MonitorStore::READING_MAX_AGE_SECONDS)) => 'stale',
            default => $value->status,
        };
        $unavailable = in_array($status, ['stale', 'unknown', 'awaiting', 'unconfigured'], true);

        return [
            'status' => $status,
            'time' => $status === 'awaiting' ? null : $time,
            'details' => $unavailable ? [] : ($value->details ?? []),
            'unavailable' => $unavailable,
        ];
    }

    private function externalSettings(): array
    {
        $settings = [];
        $heartbeats = ['scheduler' => PlatformMonitoringSettings::schedulerPingUrl()];
        foreach (array_keys(PlatformMonitoringSettings::PIPELINE_PING_URLS) as $monitor) {
            $heartbeats[$monitor] = PlatformMonitoringSettings::pipelinePingUrl($monitor);
        }

        foreach (array_keys(PlatformMonitoringSettings::EXTERNAL_PROVIDERS) as $monitor) {
            try {
                $binding = PlatformMonitoringSettings::externalBinding($monitor);
                $provider = $binding['provider'];
                $hasToken = strlen(PlatformMonitoringSettings::externalToken($provider) ?? '') >= PlatformMonitoringSettings::TOKEN_MIN_LENGTH;
                $hasBinding = $provider === ExternalMonitorProvider::Healthchecks || $binding['monitor_id'] !== null;
                $hasUrl = $monitor === 'website' || preg_match($provider->heartbeatPattern(), $heartbeats[$monitor] ?? '');
                if ($hasToken && $hasBinding && $hasUrl) {
                    $settings[$monitor] = 'awaiting';
                }
            } catch (DomainException) {
                $settings[$monitor] = 'unknown';
            }
        }

        try {
            if (strlen(PlatformMonitoringSettings::externalToken() ?? '') >= PlatformMonitoringSettings::TOKEN_MIN_LENGTH) {
                foreach (array_keys(MonitorCatalog::QUEUES) as $queue) {
                    if (PlatformMonitoringSettings::queuePingUrl($queue) !== null) {
                        $settings['worker:'.$queue] = 'awaiting';
                    }
                }
            }
        } catch (DomainException) {
            // An unreadable legacy token does not affect HetrixTools.
        }

        return $settings;
    }

    private function businessItems(User $user): array
    {
        $cryptoReview = ['values' => [Order::STATUS_CRYPTO_REVIEW]];

        return [
            ['label' => __('platform_monitoring.business.disputes'), 'count' => app(DisputeReplyReadService::class)->eventCount($user),
                'url' => OrderDisputeEventResource::getUrl('index', ['filters' => ['unread_replies' => ['isActive' => 1]]])],
            ['label' => __('platform_monitoring.business.chargebacks'), 'count' => ChargebackAlertResource::getEloquentQuery()->whereNull('order_id')->count(),
                'url' => ChargebackAlertResource::getUrl('index', ['filters' => ['unlinked' => ['isActive' => 1]]])],
            ['label' => __('platform_monitoring.business.crypto'),
                'count' => OrderResource::statusFilter(includeCrypto: true)->apply(OrderResource::getEloquentQuery(), $cryptoReview)->count(),
                'url' => OrderResource::getUrl('index', ['filters' => ['status' => $cryptoReview]])],
        ];
    }

    private function monitorFilter(): string
    {
        return array_key_exists($this->monitor, MonitorCatalog::labels()) ? $this->monitor : '';
    }

    private function search(): string
    {
        return mb_substr(trim($this->query), 0, 120);
    }

    private function viewer(): User
    {
        abort_unless(static::canAccess(), 403);

        return auth()->user();
    }
}
