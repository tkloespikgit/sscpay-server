<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use App\Filament\Support\CryptoFinanceDisplay;
use App\Models\CryptoPaymentRequest;
use App\Models\Order;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class CryptoQuotesRelationManager extends RelationManager
{
    protected static string $relationship = 'cryptoRequests';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Order && $ownerRecord->payment_type === 'crypto';
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('crypto.review.requests');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('cryptoAddress')->orderBy('id'))
            ->columns([
                TextColumn::make('cryptoAddress.address')->label(__('crypto.order.receive_address'))->copyable()->placeholder('—'),
                TextColumn::make('due_units')->label(__('crypto.order.quoted_amount'))
                    ->formatStateUsing(fn (CryptoPaymentRequest $record, string $state): string => CryptoFinanceDisplay::amount($record, $state)),
                TextColumn::make('expires_at')->label(__('crypto.review.expires_at'))->dateTime()->placeholder('—'),
                TextColumn::make('status')->label(__('admin.order.fields.status'))->badge()
                    ->formatStateUsing(fn (string $state): string => __('crypto.finance.request_states.'.$state)),
                TextColumn::make('review_reason')->label(__('crypto.finance.fields.review_reason'))->placeholder('—'),
            ])
            ->defaultSort('id')
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
