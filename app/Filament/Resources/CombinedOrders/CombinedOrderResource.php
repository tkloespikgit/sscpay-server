<?php

namespace App\Filament\Resources\CombinedOrders;

use App\Filament\Resources\CombinedOrders\Pages\ManageCombinedOrders;
use App\Filament\Resources\CombinedOrders\Pages\ViewCombinedOrder;
use App\Filament\Resources\OrderResource;
use App\Filament\Support\HasOrderStatusBadgeLink;
use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\User;
use App\Services\CombinedReceiptService;
use App\Support\OrderStatusColor;
use App\Support\Permissions;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class CombinedOrderResource extends Resource
{
    use HasOrderStatusBadgeLink;

    private const NAVIGATION_BADGE_STATUS = 'partially_paid';

    private const NAVIGATION_BADGE_TOOLTIP = 'combined.admin.partially_paid_badge';

    protected static ?string $model = CombinedOrder::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $recordTitleAttribute = 'order_no';

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.order_management');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }

        $count = static::getEloquentQuery()->where('status', self::NAVIGATION_BADGE_STATUS)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return self::statusColor(self::NAVIGATION_BADGE_STATUS);
    }

    public static function getModelLabel(): string
    {
        return __('combined.admin.title');
    }

    public static function getPluralModelLabel(): string
    {
        return static::getModelLabel();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('combined.admin.title'))->collapsible()->columns(['sm' => 2, 'xl' => 4])->columnSpanFull()->schema([
                TextEntry::make('order_no')->label(__('combined.admin.order_no'))->copyable()->wrap(),
                TextEntry::make('merchant_order_no')->label(__('admin.order.columns.merchant_order_no'))
                    ->copyable(fn (): bool => ! OrderResource::canViewAny())
                    ->wrap()
                    ->color(fn (): ?string => OrderResource::canViewAny() ? 'primary' : null)
                    ->formatStateUsing(static::merchantOrderLinkText(...))
                    ->extraAttributes(['class' => 'combined-order-merchant-link'])
                    ->url(fn (CombinedOrder $record): ?string => static::ordersListUrl($record->id)),
                TextEntry::make('status')->label(__('admin.order.columns.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('combined.admin.states.'.$state))
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextEntry::make('expires_at')->label(__('combined.admin.expires_at'))->dateTime()
                    ->placeholder(__('combined.admin.never_expires')),
                TextEntry::make('amount')->label(__('combined.total'))
                    ->suffix(fn (CombinedOrder $record): string => ' '.$record->currency)->weight(FontWeight::Bold),
                TextEntry::make('paid_amount')->label(__('combined.paid'))
                    ->suffix(fn (CombinedOrder $record): string => ' '.$record->currency)->color('success')->weight(FontWeight::Bold),
                TextEntry::make('remaining_amount')->label(__('combined.remaining'))
                    ->suffix(fn (CombinedOrder $record): string => ' '.$record->currency)->weight(FontWeight::Bold),
                TextEntry::make('paid_converted_amount')->label(__('combined.admin.paid_usd')),
                TextEntry::make('late_payment')->label(__('combined.receipt.duplicate'))
                    ->visible(fn (CombinedOrder $record): bool => $record->receipt?->duplicate_paid_at !== null)
                    ->state(__('combined.receipt.duplicate_help'))->color('danger')->weight(FontWeight::Bold)->columnSpanFull(),
                TextEntry::make('last_error_code')->label(__('combined.admin.last_error'))
                    ->visible(fn (CombinedOrder $record): bool => filled($record->last_error_code))
                    ->formatStateUsing(fn (string $state): string => __('combined.errors.'.$state)),
                TextEntry::make('order_snapshot.checkout_customer_ip')
                    ->label(__('admin.order.fields.checkout_customer_ip'))->copyable()
                    ->visible(fn (CombinedOrder $record): bool => filled($record->order_snapshot['checkout_customer_ip'] ?? null)),
                TextEntry::make('pay_url')->label(__('combined.admin.checkout'))->url(fn (CombinedOrder $record): string => $record->pay_url)
                    ->openUrlInNewTab()->copyable()->wrap()->columnSpanFull(),
            ]),
            Section::make(__('combined.receipt.title'))
                ->visible(fn (CombinedOrder $record): bool => static::canViewReceipt($record) && $record->receipt !== null)
                ->collapsible()->columns(['sm' => 2, 'xl' => 4])->columnSpanFull()
                ->schema([
                    TextEntry::make('receipt.source')->label(__('combined.receipt.source'))
                        ->formatStateUsing(fn (string $state): string => __('combined.receipt.sources.'.$state)),
                    TextEntry::make('receipt.amount')->label(__('combined.receipt.amount'))
                        ->suffix(fn (CombinedOrder $record): string => ' '.$record->currency),
                    TextEntry::make('receipt.converted_amount')->label(__('combined.receipt.amount_usd')),
                    TextEntry::make('receipt.reference')
                        ->label(fn (CombinedOrder $record): string => $record->receipt?->source === 'order'
                            ? __('combined.receipt.linked_order') : __('combined.receipt.reference'))->wrap()->copyable(),
                    TextEntry::make('receipt.operator.name')->label(__('combined.receipt.operator'))
                        ->placeholder(fn (CombinedOrder $record): string => '#'.$record->receipt?->operator_id),
                    TextEntry::make('receipt.created_at')->label(__('combined.receipt.confirmed_at'))->dateTime(),
                    TextEntry::make('receipt.reconciled_at')->label(__('combined.receipt.reconciled_at'))
                        ->visible(fn (CombinedOrder $record): bool => $record->receipt?->source === 'platform')
                        ->dateTime()->placeholder(__('combined.receipt.awaiting')),
                    TextEntry::make('receipt.duplicate_paid_at')->label(__('combined.receipt.duplicate'))
                        ->visible(fn (CombinedOrder $record): bool => $record->receipt?->duplicate_paid_at !== null)
                        ->dateTime()->color('danger'),
                    TextEntry::make('receipt.reason')->label(__('combined.receipt.reason'))->wrap()->columnSpanFull(),
                ]),
            Section::make(__('combined.history'))
                ->collapsible()
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('children')
                        ->state(fn (CombinedOrder $record): Collection => $record->loadMissing('children.paymentMethod')
                            ->children->where('merchant_id', $record->merchant_id))
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->placeholder(__('combined.admin.no_payment_records'))
                        ->table([
                            TableColumn::make(__('combined.admin.installment')),
                            TableColumn::make(__('admin.order.columns.merchant_order_no')),
                            TableColumn::make(__('admin.order.columns.payment_method')),
                            TableColumn::make(__('combined.current'))->alignment(Alignment::End),
                            TableColumn::make(__('admin.order.columns.status')),
                            TableColumn::make(__('admin.order.fields.paid_at')),
                        ])
                        ->schema([
                            TextEntry::make('combined_sequence')->label(__('combined.admin.installment'))
                                ->formatStateUsing(fn (int $state): string => __('combined.part', ['number' => $state]))
                                ->placeholder(__('admin.order.placeholders.none')),
                            TextEntry::make('merchant_order_no')->label(__('admin.order.columns.merchant_order_no'))
                                ->copyable(fn (): bool => ! OrderResource::canViewAny())
                                ->wrap()
                                ->color(fn (): ?string => OrderResource::canViewAny() ? 'primary' : null)
                                ->formatStateUsing(static::merchantOrderLinkText(...))
                                ->extraAttributes(['class' => 'combined-order-merchant-link'])
                                ->url(fn (Order $record): ?string => static::ordersListUrl($record->combined_order_id, $record->order_no)),
                            TextEntry::make('payment_method')->label(__('admin.order.columns.payment_method'))
                                ->state(fn (Order $record): ?string => OrderResource::paymentMethodLabel($record))
                                ->wrap()
                                ->placeholder(__('admin.order.placeholders.none')),
                            TextEntry::make('amount')->label(__('combined.current'))
                                ->suffix(fn (Order $record): string => ' '.$record->currency)
                                ->weight(FontWeight::SemiBold)
                                ->alignEnd(),
                            TextEntry::make('status')->label(__('admin.order.columns.status'))
                                ->badge()
                                ->formatStateUsing(fn (string $state): string => __('admin.order.statuses.'.$state))
                                ->color(fn (string $state): string => OrderStatusColor::get($state)),
                            TextEntry::make('paid_at')->label(__('admin.order.fields.paid_at'))
                                ->dateTime()
                                ->placeholder(__('admin.order.placeholders.none')),
                        ]),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'merchant', 'application', 'receipt:id,combined_order_id,source,reconciled_at,duplicate_paid_at',
            ]))
            ->columns([
                ...OrderResource::merchantColumns(),
                TextColumn::make('application.name')->label(__('admin.order.columns.application'))->toggleable(),
                TextColumn::make('order_no')->label(__('combined.admin.order_no'))->searchable()->copyable(),
                TextColumn::make('merchant_order_no')->label(__('admin.order.columns.merchant_order_no'))
                    ->searchable()
                    ->color(fn (): ?string => OrderResource::canViewAny() ? 'primary' : null)
                    ->formatStateUsing(static::merchantOrderLinkText(...))
                    ->extraAttributes(['class' => 'combined-order-merchant-link'])
                    ->url(fn (CombinedOrder $record): ?string => static::ordersListUrl($record->id)),
                TextColumn::make('status')->label(__('admin.order.columns.status'))->badge()
                    ->formatStateUsing(fn (string $state): string => __('combined.admin.states.'.$state))
                    ->color(fn (string $state): string => static::statusColor($state)),
                TextColumn::make('currency')->label(__('admin.order.fields.currency'))->toggleable(),
                TextColumn::make('amount')->label(__('combined.total')),
                TextColumn::make('paid_amount')->label(__('combined.paid'))->toggleable(),
                TextColumn::make('remaining_amount')->label(__('combined.remaining'))->toggleable(),
                TextColumn::make('receipt_state')->label(__('combined.receipt.title'))->badge()->toggleable()
                    ->state(fn (CombinedOrder $record): ?string => match (true) {
                        $record->receipt === null => null,
                        $record->receipt->duplicate_paid_at !== null => 'duplicate',
                        $record->receipt->source === 'platform' && $record->receipt->reconciled_at === null => 'awaiting',
                        default => 'confirmed',
                    })
                    ->formatStateUsing(fn (string $state): string => __('combined.receipt.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        'duplicate' => 'danger',
                        'awaiting' => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('created_at')->label(__('admin.order.columns.created_at'))->dateTime()->sortable()->toggleable(),
            ])->filters([
                OrderResource::agentFilter(),
                OrderResource::merchantFilter(),
                OrderResource::applicationFilter(),
                SelectFilter::make('status')->label(__('admin.order.columns.status'))->multiple()->options(__('combined.admin.states')),
                SelectFilter::make('receipt_state')->label(__('combined.receipt.title'))
                    ->options([
                        'all' => __('combined.receipt.all'),
                        'awaiting' => __('combined.receipt.awaiting'),
                        'duplicate' => __('combined.receipt.duplicate'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'all' => $query->has('receipt'),
                        'awaiting' => $query->whereHas('receipt', fn (Builder $receipts): Builder => $receipts
                            ->where('source', 'platform')->whereNull('reconciled_at')),
                        'duplicate' => $query->whereHas('receipt', fn (Builder $receipts): Builder => $receipts
                            ->whereNotNull('duplicate_paid_at')),
                        default => $query,
                    }),
            ])->recordActions([
                ViewAction::make()->authorize(fn (CombinedOrder $record): bool => static::canView($record)),
            ])->defaultSort('created_at', 'desc');
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->status && $user->can(Permissions::COMBINED_ORDERS_VIEW);
    }

    public static function canViewReceipt(CombinedOrder $record): bool
    {
        $user = auth()->user();

        return $user instanceof User && CombinedReceiptService::canViewReceipt($user, $record);
    }

    private static function merchantOrderLinkText(string $state): string|HtmlString
    {
        if (! OrderResource::canViewAny()) {
            return $state;
        }

        return new HtmlString('<span style="text-decoration: underline; text-decoration-thickness: 1px; text-underline-offset: 0.2em;">'.e($state).'</span>');
    }

    private static function ordersListUrl(int $combinedOrderId, ?string $childOrderNo = null): ?string
    {
        return OrderResource::canViewAny() ? OrderResource::getUrl('index', [
            'filters' => ['combined_payment' => [
                'combined_order_id' => $combinedOrderId,
                'child_order_no' => $childOrderNo,
            ]],
        ]) : null;
    }

    private static function statusColor(string $state): string
    {
        return match ($state) {
            'paid' => 'success',
            'review' => 'danger',
            'partially_paid' => 'warning',
            default => 'gray',
        };
    }

    public static function canView(Model $record): bool
    {
        return static::canViewAny() && static::getEloquentQuery()->whereKey($record->id)->exists();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCombinedOrders::route('/'),
            'view' => ViewCombinedOrder::route('/{record}'),
        ];
    }
}
