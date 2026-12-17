<?php

namespace App\Filament\Resources\SystemConfigResource\Pages;

use App\Filament\Resources\SystemConfigResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;

class ListSystemConfigs extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = SystemConfigResource::class;

    public function mount(): void
    {
        parent::mount();

        $tabs = $this->getCachedTabs();
        $tab = $this->activeTab;
        $group = $this->tableFilters['group']['value'] ?? null;

        if ($tab !== 'all' && isset($tabs[$tab])) {
            $this->tableFilters['group']['value'] = $tab;

            return;
        }

        if ($group === '__ungrouped') {
            $group = 'ungrouped';
        } elseif (is_string($group) && $group !== '' && $group !== 'ungrouped' && ! str_starts_with($group, 'group:')) {
            $group = 'group:'.$group;
        }

        $this->activeTab = is_string($group) && isset($tabs[$group]) ? $group : 'all';
        $this->tableFilters['group']['value'] = $this->activeTab === 'all' ? null : $this->activeTab;
    }

    protected function headerFilterColumns(): array
    {
        return [
            'group' => 'group',
            'value_type' => 'value_type',
        ];
    }

    public function getTitle(): string
    {
        return __('admin.system_config.nav_label');
    }

    public function getSubheading(): ?string
    {
        return __('admin.system_config.list_description');
    }

    public function updatedActiveTab(): void
    {
        $group = $this->activeTab !== 'all' && isset($this->getCachedTabs()[$this->activeTab]) ? $this->activeTab : null;

        $this->tableFilters['group']['value'] = $group;
        $this->tableDeferredFilters['group']['value'] = $group;
        $this->handleTableFilterUpdates();

        parent::updatedActiveTab();
    }

    protected function handleTableFilterUpdates(): void
    {
        $group = $this->tableFilters['group']['value'] ?? null;
        $this->activeTab = is_string($group) && isset($this->getCachedTabs()[$group]) ? $group : 'all';

        parent::handleTableFilterUpdates();
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $groups = SystemConfigResource::getEloquentQuery()
            ->select('group')
            ->selectRaw('COUNT(*) as config_count')
            ->groupBy('group')
            ->orderBy('group')
            ->get();

        $tabs = [
            'all' => Tab::make(__('admin.system_config.all_groups'))
                ->badge($groups->sum('config_count')),
        ];

        foreach ($groups as $configGroup) {
            $group = $configGroup->group;
            $tabs[$group === null ? 'ungrouped' : 'group:'.$group] = Tab::make(SystemConfigResource::groupLabel($group))
                ->badge($configGroup->config_count);
        }

        return $tabs;
    }
}
