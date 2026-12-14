<?php

namespace App\Filament\Resources\OrderDisputeEventResource\Pages;

use App\Filament\Resources\OrderDisputeEventResource;
use App\Filament\Support\HasOrderHeaderFilters;
use Filament\Resources\Pages\ListRecords;

class ListOrderDisputeEvents extends ListRecords
{
    use HasOrderHeaderFilters;

    protected static string $resource = OrderDisputeEventResource::class;

    public function setUnreadRepliesFilter(bool $enabled): void
    {
        abort_unless(OrderDisputeEventResource::canViewAny(), 403);

        $this->tableFilters['unread_replies']['isActive'] = $enabled;

        if ($this->tableDeferredFilters !== null) {
            $this->tableDeferredFilters['unread_replies']['isActive'] = $enabled;
        }

        $this->handleTableFilterUpdates();
    }

    protected function getHeaderActions(): array
    {
        // 开立只能从订单详情页发起（前置条件校验 + 冻结资金），这里不放建表单入口。
        return [];
    }
}
