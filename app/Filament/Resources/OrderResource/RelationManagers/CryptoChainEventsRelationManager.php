<?php

namespace App\Filament\Resources\OrderResource\RelationManagers;

use App\Filament\Support\CryptoFinanceDisplay;
use App\Models\CryptoChainEvent;
use App\Models\Order;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class CryptoChainEventsRelationManager extends RelationManager
{
    protected static string $relationship = 'cryptoChainEvents';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Order && $ownerRecord->payment_type === 'crypto';
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('crypto.order.transfers');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('cryptoPaymentRequest.cryptoAddress'))
            ->columns([
                TextColumn::make('cryptoPaymentRequest.cryptoAddress.address')->label(__('crypto.order.receive_address'))->copyable()->placeholder('—'),
                TextColumn::make('transaction_hash')->label(__('crypto.finance.fields.transaction_hash'))->copyable()->wrap(),
                TextColumn::make('amount_units')->label(__('crypto.order.transfer_amount'))
                    ->formatStateUsing(fn (CryptoChainEvent $record, string $state): string => CryptoFinanceDisplay::amount($record, $state)),
                TextColumn::make('chain_status')->label(__('crypto.finance.fields.chain_status'))
                    ->state(fn (CryptoChainEvent $record): string => __('crypto.finance.chain_states.'.CryptoFinanceDisplay::eventStatus($record))),
                TextColumn::make('crypto_payment_request_id')->label(__('crypto.finance.fields.request_id')),
            ])
            ->defaultSort('crypto_chain_events.id')
            ->headerActions([])
            ->recordActions([])
            ->toolbarActions([]);
    }
}
