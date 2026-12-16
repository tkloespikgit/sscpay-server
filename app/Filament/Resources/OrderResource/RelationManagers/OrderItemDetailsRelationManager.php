<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use App\Models\Order;
use App\Models\User;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;

abstract class OrderItemDetailsRelationManager extends RelationManager
{
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = auth()->user();

        return $ownerRecord instanceof Order
            && $user instanceof User
            && $user->status
            && $user->is_super_admin;
    }

    public function mount(): void
    {
        abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->pageClass ?? static::class), 403);

        parent::mount();
    }

    public function canCreate(): bool
    {
        return false;
    }
}
