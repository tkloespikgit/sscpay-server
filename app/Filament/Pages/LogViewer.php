<?php

namespace App\Filament\Pages;

use AchyutN\FilamentLogViewer\Contracts\LogProvider;
use AchyutN\FilamentLogViewer\LogTable;
use App\Filament\Support\HasOrderHeaderFilters;
use App\Filament\Support\RecentLogProvider;
use App\Models\PlatformMonitorAlert;
use App\Services\PlatformMonitoring\MonitorCatalog;
use App\Services\PlatformMonitoring\PaymentStatusDiscrepancies;
use Filament\Actions\Action;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/** @phpstan-import-type LogRow from LogProvider */
class LogViewer extends LogTable
{
    use HasOrderHeaderFilters;

    protected static bool $isDiscovered = false;

    #[Url(as: 'alert')]
    public string $logAlert = '';

    #[Url(as: 'order')]
    public string $systemOrder = '';

    protected function headerFilterColumns(): array
    {
        return ['file' => 'file'];
    }

    protected function canApplyHeaderFilters(): bool
    {
        return static::canAccess();
    }

    #[Computed]
    public function correlatedAlert(): ?PlatformMonitorAlert
    {
        return ctype_digit($this->logAlert) ? PlatformMonitorAlert::query()->find($this->logAlert) : null;
    }

    public function getSubheading(): string
    {
        $scope = __('admin.log_viewer.scope_description', [
            'size' => RecentLogProvider::MAX_SOURCE_BYTES / 1024 / 1024,
            'count' => RecentLogProvider::MAX_ROWS,
        ]);

        if ($this->systemOrder !== '') {
            return __('admin.log_viewer.correlated_order', ['order' => $this->systemOrder]).' '.$scope;
        }

        if ($this->logAlert === '') {
            return $scope;
        }

        $alert = $this->correlatedAlert;
        if (! $alert) {
            return __('admin.log_viewer.correlated_alert_missing').' '.$scope;
        }

        $description = __('admin.log_viewer.correlated_alert', [
            'task' => MonitorCatalog::label($alert->key),
            'time' => $this->alertTime($alert)->toDateTimeString(),
        ]);

        return implode(' ', array_filter([
            $description,
            str_starts_with($alert->key, 'external:') ? __('admin.log_viewer.correlated_external') : null,
            $scope,
        ]));
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table)
            ->filtersFormColumns(['default' => 1, 'sm' => 2, 'lg' => 4])
            ->searchPlaceholder(__('admin.log_viewer.search_placeholder'));
        $table->getColumn('file')?->toggleable();

        return $this->logAlert !== '' || $this->systemOrder !== ''
            ? $table->emptyStateHeading(__('admin.log_viewer.correlated_empty'))
            : $table;
    }

    protected function getHeaderActions(): array
    {
        $actions = parent::getHeaderActions();

        if ($this->logAlert !== '' || $this->systemOrder !== '') {
            array_unshift($actions, Action::make('allLogs')
                ->label(__('admin.log_viewer.all_logs'))
                ->url(static::getUrl()));
        }

        return $actions;
    }

    protected function applyDateFilter(Collection $records, ?array $filters): Collection
    {
        $until = $filters['date']['until'] ?? null;
        if (filled($until)) {
            $filters['date']['until'] = $until.' 23:59:59';
        }

        return parent::applyDateFilter($records, $filters);
    }

    /**
     * @param  Collection<int|string, LogRow>  $records
     * @return Collection<int|string, LogRow>
     */
    protected function applySearchFilter(Collection $records, ?string $search): Collection
    {
        if ($this->systemOrder !== '') {
            $order = mb_strtolower($this->systemOrder);
            $pattern = '/(?<![\pL\pN_-])'.preg_quote($order, '/').'(?![\pL\pN_-])/u';
            $records = $records->filter(fn (array $log): bool => preg_match($pattern, mb_strtolower($log['message'])) === 1
                || $this->contextMatchesOrderNumber($log['context'] ?? [], $order, ['order_no']));
        } elseif ($this->logAlert !== '') {
            $records = $this->filterAlertLogs($records, $this->correlatedAlert);
        }

        $needle = mb_strtolower(trim($search ?? ''));
        if ($needle === '') {
            return $records;
        }

        return $records->filter(fn (array $log): bool => str_contains(mb_strtolower($log['message']), $needle)
            || $this->contextMatchesOrderNumber($log['context'] ?? [], $needle));
    }

    /**
     * @param  Collection<int|string, LogRow>  $records
     * @return Collection<int|string, LogRow>
     */
    private function filterAlertLogs(Collection $records, ?PlatformMonitorAlert $alert): Collection
    {
        if (! $alert) {
            return collect();
        }

        $time = $this->alertTime($alert);
        $from = $time->copy()->subMinutes(15)->toDateTimeString();
        $until = $time->copy()->addMinutes(15)->toDateTimeString();
        $nearby = $records->filter(fn (array $log): bool => $log['date'] >= $from && $log['date'] <= $until);
        $key = str_starts_with($alert->key, 'external:') ? substr($alert->key, 9) : $alert->key;
        if (MonitorCatalog::isPaymentDiscrepancy($key)) {
            $channelId = substr($key, strlen(PaymentStatusDiscrepancies::KEY) + 1);
            $matched = $nearby->filter(fn (array $log): bool => str_starts_with($log['message'], PaymentStatusDiscrepancies::KEY.':')
                && (string) ($log['context']['payment_method_id'] ?? '') === $channelId);

            return $matched->isEmpty() ? $nearby : $matched;
        }

        $terms = match (true) {
            str_starts_with($key, 'queue:') => [$key, explode(':', $key, 3)[2] ?? $key],
            $key === 'accounting', $key === 'manual-accounting' => [$key, 'OrderAccountingTask', 'OrderAccountingService', '记账'],
            $key === 'settlement' => [$key, 'OrderSettlement', 'orders:settle-due', '结算'],
            $key === 'fund-freeze' => [$key, 'MerchantFundFreeze', 'fund-freezes:release-due', '保证金释放'],
            $key === 'crypto-verify' => [$key, 'VerifyCryptoReceipts', 'crypto:verify-receipts'],
            $key === 'crypto-settlement' => [$key, 'SettleCryptoPayments', 'crypto:settle-payments'],
            str_starts_with($key, 'exchange-rate-') => [$key, 'FetchExchangeRates', 'exchange:fetch', '汇率'],
            default => [$key],
        };
        $pattern = '/'.implode('|', array_map(fn (string $term): string => preg_quote($term, '/'), $terms)).'/iu';
        $matched = $nearby->filter(fn (array $log): bool => preg_match($pattern, implode("\n", [
            $log['message'], $log['description'], $log['raw_stack'], json_encode($log['context'], JSON_UNESCAPED_UNICODE),
        ])) === 1);

        return $matched->isEmpty() ? $nearby : $matched;
    }

    private function alertTime(PlatformMonitorAlert $alert): Carbon
    {
        return Carbon::parse($alert->history[0]['at'] ?? $alert->created_at)->setTimezone(config('app.timezone'));
    }

    /**
     * @param  array<array-key, mixed>  $context
     * @param  list<string>  $keys
     */
    private function contextMatchesOrderNumber(array $context, string $needle, array $keys = ['order_no', 'merchant_order_no']): bool
    {
        foreach ($context as $key => $value) {
            if (is_array($value) && $this->contextMatchesOrderNumber($value, $needle, $keys)) {
                return true;
            }

            if (in_array($key, $keys, true)
                && (is_string($value) || is_int($value))
                && mb_strtolower((string) $value) === $needle) {
                return true;
            }
        }

        return false;
    }
}
