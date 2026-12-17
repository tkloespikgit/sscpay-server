<?php

namespace App\Filament\Pages;

use AchyutN\FilamentLogViewer\Contracts\LogProvider;
use AchyutN\FilamentLogViewer\LogTable;
use App\Filament\Support\HasOrderHeaderFilters;
use App\Filament\Support\RecentLogProvider;
use Filament\Tables\Table;
use Illuminate\Support\Collection;

/** @phpstan-import-type LogRow from LogProvider */
class LogViewer extends LogTable
{
    use HasOrderHeaderFilters;

    protected static bool $isDiscovered = false;

    protected function headerFilterColumns(): array
    {
        return ['file' => 'file'];
    }

    protected function canApplyHeaderFilters(): bool
    {
        return static::canAccess();
    }

    public function getSubheading(): string
    {
        return __('admin.log_viewer.scope_description', [
            'size' => RecentLogProvider::MAX_SOURCE_BYTES / 1024 / 1024,
            'count' => RecentLogProvider::MAX_ROWS,
        ]);
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table);
        $table->getColumn('file')?->toggleable();

        return $table
            ->filtersFormColumns(['default' => 1, 'sm' => 2, 'lg' => 4])
            ->searchPlaceholder(__('admin.log_viewer.search_placeholder'));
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
        $needle = mb_strtolower(trim($search ?? ''));
        if ($needle === '') {
            return $records;
        }

        return $records->filter(fn (array $log): bool => str_contains(mb_strtolower($log['message']), $needle)
            || $this->contextMatchesOrderNumber($log['context'] ?? [], $needle));
    }

    /** @param array<array-key, mixed> $context */
    private function contextMatchesOrderNumber(array $context, string $needle): bool
    {
        foreach ($context as $key => $value) {
            if (is_array($value) && $this->contextMatchesOrderNumber($value, $needle)) {
                return true;
            }

            if (in_array($key, ['order_no', 'merchant_order_no'], true)
                && (is_string($value) || is_int($value))
                && mb_strtolower((string) $value) === $needle) {
                return true;
            }
        }

        return false;
    }
}
