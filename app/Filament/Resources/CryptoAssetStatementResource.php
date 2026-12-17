<?php

namespace App\Filament\Resources;

use App\Filament\Resources\CryptoAssetStatementResource\Pages\ManageCryptoAssetStatements;
use App\Filament\Support\CryptoFinanceDisplay as Display;
use App\Filament\Support\CryptoFinanceResource;
use App\Models\CryptoAssetStatement;
use App\Support\CryptoFinanceAccess;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CryptoAssetStatementResource extends CryptoFinanceResource
{
    protected static ?string $model = CryptoAssetStatement::class;

    protected static ?int $navigationSort = 2;

    protected static string $cryptoLabel = 'statement';

    public static function getEloquentQuery(): Builder
    {
        $query = CryptoAssetStatement::query()->fromSub(CryptoAssetStatement::lines(), (new CryptoAssetStatement)->getTable());

        return CryptoFinanceAccess::scope($query)->with('merchant:id,name,status,owner_id');
    }

    public static function table(Table $table): Table
    {
        return $table->arguments(['toolbarDescription' => __('crypto.finance.statement_help')])->columns([
            TextColumn::make('merchant.name')->label(__('admin.finance.fields.merchant'))->searchable(),
            TextColumn::make('kind')->label(__('crypto.finance.fields.action'))->badge()
                ->formatStateUsing(fn (string $state): string => __('crypto.finance.statement_kinds.'.$state))
                ->color(fn (string $state): string => $state === 'income' ? 'success' : 'warning'),
            Display::network(),
            TextColumn::make('asset')->label(__('crypto.config.asset')),
            Display::column('amount_units'),
            Display::column('balance_before_units', 'statement_balance_before'),
            Display::column('balance_after_units', 'statement_balance_after'),
            TextColumn::make('reference')->label(__('crypto.finance.statement_reference'))->searchable()->placeholder('—')
                ->url(fn (CryptoAssetStatement $record): ?string => $record->kind === 'income' && $record->order_id
                    ? OrderResource::getUrl('view', ['record' => $record->order_id]) : null),
            TextColumn::make('status')->label(__('crypto.finance.fields.statement_status'))->badge()
                ->formatStateUsing(fn (CryptoAssetStatement $record, string $state): string => $record->kind === 'withdrawal'
                    ? __('crypto.finance.states.'.$state) : __('crypto.finance.request_states.credited')),
            TextColumn::make('created_at')->label(__('admin.finance.fields.created_at'))->dateTime()->sortable(),
        ])->filters([
            SelectFilter::make('kind')->label(__('crypto.finance.fields.action'))->options(__('crypto.finance.statement_kinds')),
            Display::merchantFilter(),
            ...Display::filters(),
        ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return ['index' => ManageCryptoAssetStatements::route('/')];
    }
}
