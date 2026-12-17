<?php

namespace App\Filament\Resources;

use App\Exceptions\BalanceOperationException;
use App\Filament\Resources\CryptoPaymentReviewResource\Pages\ManageCryptoPaymentReviews;
use App\Filament\Support\CryptoFinanceDisplay;
use App\Filament\Support\CryptoFinanceResource;
use App\Filament\Support\CryptoOrderDisplay;
use App\Filament\Support\FinanceSecurity;
use App\Models\CryptoAddressCheck;
use App\Models\CryptoPaymentResolution;
use App\Models\Order;
use App\Models\User;
use App\Services\CryptoAddressCheckService;
use App\Services\CryptoBalanceService;
use App\Services\CryptoPaymentEvidenceService;
use App\Services\CryptoQuoteService;
use App\Support\CryptoAmount;
use App\Support\CryptoAssetRegistry;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoFinanceAccess;
use App\Support\Permissions;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Component;

class CryptoPaymentReviewResource extends CryptoFinanceResource
{
    protected static ?string $model = Order::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string $cryptoLabel = 'reviews';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('payment_type', 'crypto')->whereHas('cryptoRequests')
            ->with([...CryptoOrderDisplay::RELATIONS, 'cryptoRequests.cryptoAddress', 'cryptoResolutions.operator:id,name']);
    }

    public static function table(Table $table): Table
    {
        return $table->arguments(['toolbarDescription' => __('crypto.review.help')])->columns([
            TextColumn::make('order_no')->label(__('admin.finance.txn.order_no'))->searchable(),
            TextColumn::make('merchant.name')->label(__('admin.finance.fields.merchant'))->searchable(),
            TextColumn::make('denomination')->label(__('crypto.order.denomination'))->state(fn (Order $record): string => CryptoOrderDisplay::denomination($record)),
            TextColumn::make('accounting_state')->label(__('crypto.review.accounting_state'))->state(fn (Order $record): string => CryptoOrderDisplay::state($record))->badge(),
            TextColumn::make('net')->label(__('crypto.order.net'))->state(fn (Order $record): string => CryptoOrderDisplay::amount($record)),
            TextColumn::make('fee')->label(__('crypto.order.fee'))->state(fn (Order $record): string => CryptoOrderDisplay::amount($record, 'fee')),
            TextColumn::make('created_at')->label(__('admin.finance.fields.created_at'))->dateTime()->sortable(),
        ])->filters([
            Filter::make('review')->label(__('crypto.order.review'))->query(fn (Builder $query): Builder => $query->whereHas('cryptoRequests',
                fn (Builder $q): Builder => $q->where(fn ($state) => $state->where('status', 'review')->orWhereNotNull('review_reason')->orWhere('status', 'partial')))),
        ])->recordActions([ViewAction::make(), OrderResource::queryCryptoAddressAction(), self::reconcileAction(), self::recheckAction()])->defaultSort('id', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('order_no')->label(__('admin.finance.txn.order_no')),
            TextEntry::make('quote')->label(__('crypto.order.rate'))->state(fn (Order $record): string => CryptoOrderDisplay::rate($record))->columnSpanFull(),
            RepeatableEntry::make('cryptoRequests')->label(__('crypto.review.requests'))->columnSpanFull()->schema([
                TextEntry::make('id')->label(__('crypto.finance.fields.request_id')),
                TextEntry::make('cryptoAddress.address')->label(__('crypto.finance.fields.receive_address'))->copyable(),
                TextEntry::make('due_units')->label(__('crypto.review.expected'))->formatStateUsing(fn ($record, string $state): string => CryptoFinanceDisplay::amount($record, $state)),
                TextEntry::make('expires_at')->label(__('crypto.review.expires_at'))->dateTime(),
                TextEntry::make('status')->label(__('crypto.finance.fields.request_status'))->formatStateUsing(fn (string $state): string => __('crypto.finance.request_states.'.$state)),
                TextEntry::make('review_reason')->label(__('crypto.finance.fields.review_reason'))->placeholder('—'),
                TextEntry::make('history_checked_at')->label(__('crypto.review.history_checked_at'))->dateTime()->placeholder('—'),
            ])->columns(3),
            RepeatableEntry::make('cryptoResolutions')->label(__('crypto.review.audit'))->columnSpanFull()->schema([
                TextEntry::make('action')->label(__('crypto.finance.fields.action'))->formatStateUsing(fn (string $state): string => __('crypto.review.actions.'.$state)),
                TextEntry::make('operator.name')->label(__('admin.finance.txn.operator')),
                TextEntry::make('created_at')->label(__('admin.finance.fields.created_at'))->dateTime(),
                ...array_map(fn (string $field): TextEntry => TextEntry::make($field)->label(__('crypto.review.fields.'.$field))
                    ->formatStateUsing(fn (CryptoPaymentResolution $record, string $state): string => CryptoFinanceDisplay::amount($record, $state)),
                    ['gross_before_units', 'gross_after_units', 'fee_before_units', 'fee_after_units', 'net_before_units', 'net_after_units', 'balance_before_units', 'balance_after_units', 'debt_before_units', 'debt_after_units']),
                TextEntry::make('reason')->label(__('crypto.finance.fields.reason'))->columnSpanFull(),
                TextEntry::make('evidence_hash')->label(__('crypto.review.evidence_hash'))->copyable()->columnSpanFull(),
            ])->columns(3),
        ]);
    }

    private static function allowed(Order $order): bool
    {
        return $order->payment_type === 'crypto' && $order->merchant !== null
            && CryptoFinanceAccess::allowed(CryptoFinanceAccess::user(), Permissions::CRYPTO_PAYMENTS_RECONCILE, $order->merchant, platformOnly: true);
    }

    public static function reconcileAction(): Action
    {
        return Action::make('reconcile')
            ->label(fn (Order $record): string => $record->cryptoIncome ? __('crypto.review.reconcile') : __('crypto.review.confirm_receipt'))
            ->color(fn (Order $record): string => $record->cryptoIncome ? 'warning' : 'success')
            ->visible(fn (Order $record): bool => self::canReconcilePayment($record))
            ->modalSubmitActionLabel(fn (Action $action): string => $action->getLabel())
            ->extraModalWindowAttributes(fn (Action $action): array => self::previewIssue($action) === 'checking'
                ? ['wire:poll.3s' => 'refreshCryptoReceipt'] : [])
            ->modalSubmitAction(fn (Action $action, Action $review): Action|false => self::previewIssue($review) === null ? $action : false)
            ->extraModalFooterActions(fn (Action $action): array => in_array(self::previewIssue($action), ['history', 'exhausted', 'confirming', 'no_payment'], true)
                ? [OrderResource::queryCryptoAddressAction()->label(__('crypto.address_check.query_chain'))->cancelParentActions()]
                : [])
            ->modalDescription(function (Order $record, Action $action): string {
                $issue = self::previewIssue($action);
                if ($issue !== null) {
                    return __('crypto.review.errors')[$issue] ?? __('crypto.review.errors.evidence');
                }

                return match (true) {
                    $record->cryptoIncome !== null => __('crypto.review.confirm_help'),
                    self::isPlatformStaff() => __('crypto.review.confirm_receipt_help'),
                    default => __('crypto.review.merchant_confirm_receipt_help'),
                };
            })
            ->fillForm(function (Order $record, Component $livewire, CryptoAddressCheckService $checks): array {
                abort_unless(self::canReconcilePayment($record), 403);
                $check = null;
                if ($record->cryptoIncome === null && auth()->user()->can(Permissions::ORDERS_VIEW)) {
                    try {
                        $check = $checks->requestManual(auth()->user(), $record);
                    } catch (DomainException) {
                        return self::receiptFormData($record, $livewire, null, 'check_failed');
                    }
                }

                return self::receiptFormData($record, $livewire, $check);
            })
            ->schema(fn (Order $record, Action $action): array => [
                $record->cryptoIncome
                    ? TextInput::make('actual_received')->label(__('crypto.review.observed'))->disabled()->dehydrated(false)
                    : Grid::make(3)->columnSpanFull()->schema([
                        self::comparisonEntry('expected_amount', __('crypto.review.expected_amount')),
                        self::comparisonEntry('actual_received', __('crypto.order.received_amount')),
                        self::comparisonEntry('receipt_difference', __('crypto.review.difference')),
                    ]),
                TextInput::make('current_net')->label(__('crypto.review.fields.net_before_units'))->disabled()->dehydrated(false),
                ...(self::isPlatformStaff() ? [
                    TextInput::make('proposed_fee')->label(__('crypto.review.fields.fee_after_units'))->disabled()->dehydrated(false),
                ] : []),
                TextInput::make('proposed_net')->label(__('crypto.review.fields.net_after_units'))->disabled()->dehydrated(false),
                Group::make([
                    Textarea::make('reason')->label(__('crypto.finance.fields.reason'))->required()->maxLength(500),
                    Checkbox::make('acknowledge')
                        ->label(fn (Order $record): string => match (true) {
                            $record->cryptoIncome !== null => __('crypto.review.acknowledge'),
                            self::isPlatformStaff() => __('crypto.review.accept_difference'),
                            default => __('crypto.review.merchant_accept_difference'),
                        })
                        ->required()->accepted(),
                    FinanceSecurity::codeField(),
                ])->columnSpanFull()->hidden(fn (): bool => self::previewIssue($action) !== null),
            ])->action(function (Order $record, array $data, Component $livewire): void {
                abort_unless(self::canReconcilePayment($record), 403);
                $preview = $livewire->cryptoReceiptPreview;
                if (! $preview || $preview['order_id'] !== $record->id || $preview['issue'] !== null) {
                    return;
                }
                try {
                    app(CryptoBalanceService::class)->reconcileOrder($record->merchant_id, $record->id, auth()->user(),
                        $preview['request_key'], $preview['hash'], $data['reason'], $data['mfa_code'] ?? null,
                        confirmOnly: $preview['confirm_only'], addressCheckId: $preview['check_id']);
                    $record->refresh();
                    $livewire->dispatch('refresh-sidebar');
                    Notification::make()->success()->title(__('crypto.finance.saved'))->send();
                } catch (BalanceOperationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
            });
    }

    /** @return array<string, string> */
    public static function receiptFormData(Order $record, Component $livewire, ?CryptoAddressCheck $check, ?string $issue = null): array
    {
        $evidence = app(CryptoPaymentEvidenceService::class)->capture($record);
        $request = $evidence['request'];
        $income = $record->cryptoIncome;
        $received = $income ? $evidence['gross'] : $evidence['confirmed_gross'];
        $fee = app(CryptoQuoteService::class)->feeForGross($received, $income?->fee_snapshot ?? $request->quote_snapshot);
        $places = app(CryptoAssetRegistry::class)->payableDecimals($request->network, $request->asset);
        $format = fn (string $units): string => CryptoAmount::present($units, $request->decimals, $places).' '.$request->asset;
        $difference = bcsub($received, $request->due_units, 0);

        $issue ??= match ($check?->status) {
            'pending', 'running' => 'checking',
            'completed', null => $evidence['issue'] ?? (! $income && $received === '0' ? 'no_payment' : null),
            default => 'check_failed',
        };
        $livewire->cryptoReceiptPreview = [
            'order_id' => $record->id, 'check_id' => $check?->id, 'started_at' => now()->timestamp,
            'issue' => $issue, 'confirm_only' => $income === null, 'hash' => $evidence['hash'], 'request_key' => (string) Str::uuid(),
        ];

        return [
            'expected_amount' => $format($request->due_units),
            'actual_received' => $format($received),
            'receipt_difference' => match (bccomp($difference, '0', 0)) {
                -1 => __('crypto.review.short_by', ['amount' => $format(substr($difference, 1))]),
                1 => __('crypto.review.over_by', ['amount' => $format($difference)]),
                default => __('crypto.review.exact_amount'),
            },
            ...(self::isPlatformStaff() ? ['proposed_fee' => $format($fee)] : []),
            'proposed_net' => $format(bcsub($received, $fee, 0)),
            'current_net' => CryptoOrderDisplay::amount($record),
        ];
    }

    private static function previewIssue(Action $action): ?string
    {
        return $action->getLivewire()->cryptoReceiptPreview['issue'] ?? null;
    }

    private static function comparisonEntry(string $name, string $label): TextEntry
    {
        return TextEntry::make($name)->label($label)
            ->state(fn (TextEntry $component): ?string => $component->getRawState())
            ->extraAttributes(['style' => 'overflow-wrap: anywhere']);
    }

    public static function canReconcilePayment(Order $order): bool
    {
        if ($order->cryptoIncome !== null) {
            return self::allowed($order);
        }

        $user = CryptoFinanceAccess::user();

        return CryptoFinanceAccess::canConfirmPayment($user, $order->merchant)
            && ($order->status === Order::STATUS_CRYPTO_REVIEW || $user->isPlatformStaff())
            && CryptoCheckoutGuard::canCreditOrder($order, manual: true)
            && $order->cryptoRequests->isNotEmpty()
            && CryptoCheckoutGuard::needsReview($order, $order->cryptoRequests);
    }

    private static function isPlatformStaff(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isPlatformStaff();
    }

    public static function recheckAction(): Action
    {
        return Action::make('recheck')->label(__('crypto.review.actions.recheck'))->visible(fn (Order $record): bool => self::allowed($record))
            ->modalDescription(__('crypto.review.recheck_help'))->schema([
                Textarea::make('reason')->label(__('crypto.finance.fields.reason'))->required()->maxLength(500), FinanceSecurity::codeField(),
            ])->action(function (Order $record, array $data, Component $livewire): void {
                abort_unless(self::canView($record), 403);
                try {
                    app(CryptoBalanceService::class)->recheckOrder($record->merchant_id, $record->id, auth()->user(), $data['reason'], $data['mfa_code'] ?? null);
                    $livewire->dispatch('refresh-sidebar');
                    Notification::make()->success()->title(__('crypto.finance.saved'))->send();
                } catch (BalanceOperationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
            });
    }

    public static function getPages(): array
    {
        return ['index' => ManageCryptoPaymentReviews::route('/')];
    }
}
