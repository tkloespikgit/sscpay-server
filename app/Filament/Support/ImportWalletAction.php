<?php

namespace App\Filament\Support;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\CryptoWalletImportService;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;

final class ImportWalletAction
{
    public static function allowed(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && PaymentMethodResource::canCreate() && CryptoWalletImportService::allowed($actor);
    }

    public static function make(): Action
    {
        return Action::make('importWallet')
            ->label(__('wallet_import.title'))
            ->icon('heroicon-o-arrow-up-tray')
            ->color('gray')
            ->visible(fn (): bool => self::allowed())
            ->authorize(fn (): bool => self::allowed())
            ->databaseTransaction(false)
            ->modalWidth('3xl')
            ->modalDescription(__('wallet_import.help'))
            ->modalSubmitActionLabel(__('wallet_import.confirm'))
            ->modalSubmitAction(fn (Action $action, ListPaymentMethods $livewire): Action => $action->disabled($livewire->walletPreview === null))
            ->mountUsing(function (Schema $schema, ListPaymentMethods $livewire): void {
                $livewire->walletPreview = null;
                $schema->fill();
            })
            ->schema([
                ViewField::make('package')
                    ->label(__('wallet_import.package'))
                    ->view('filament.resources.payment-method-resource.wallet-package')
                    ->dehydrated(false),
                Grid::make(2)
                    ->visible(fn (ListPaymentMethods $livewire): bool => $livewire->walletPreview !== null)
                    ->schema([
                        CheckboxList::make('selected')
                            ->label(__('wallet_import.select'))
                            ->options(fn (ListPaymentMethods $livewire): array => self::entries($livewire)
                                ->map(fn (array $entry): string => $entry['config']['asset'].' · '.$entry['config']['network'])->all())
                            ->descriptions(fn (ListPaymentMethods $livewire): array => self::entries($livewire)
                                ->map(fn (array $entry): HtmlString => new HtmlString(view('filament.resources.payment-method-resource.wallet-entry', compact('entry'))->render()))->all())
                            ->required()->bulkToggleable()->columnSpanFull(),
                        Select::make('merchant_id')
                            ->label(__('admin.payment_method.fields.merchant'))
                            ->helperText(__('wallet_import.custody'))
                            ->options(fn (): array => self::targets(auth()->user()))
                            ->default(fn () => auth()->user()->merchant_id)
                            ->disabled(fn (): bool => ! auth()->user()->isPlatformStaff())
                            ->dehydrated()->required()->searchable(),
                        TextInput::make('prefix')
                            ->label(__('wallet_import.prefix'))
                            ->default('SSCPay')->required()->maxLength(CryptoWalletImportService::MAX_PREFIX_LENGTH),
                        TextInput::make('fee_percent')
                            ->label(__('admin.payment_method.fields.fee_percent'))
                            ->visible(fn (): bool => PaymentMethodResource::canManageFinancialSettings())
                            ->required()->numeric()->minValue(0)->maxValue(PaymentMethod::maxFeePercent('crypto'))
                            ->rules(['decimal:0,4'])->suffix('%')->default('0'),
                        self::amount('fee_fixed')->visible(fn (): bool => PaymentMethodResource::canManageFinancialSettings()),
                        self::amount('max_amount_per_transaction')->helperText(__('wallet_import.limit')),
                        FinanceSecurity::codeField(),
                    ]),
            ])
            ->action(function (array $data, ListPaymentMethods $livewire, Schema $schema, CryptoWalletImportService $service): void {
                try {
                    $results = $service->import(auth()->user(), $livewire->walletPreview ?? [], $data);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                $livewire->walletPreview = null;
                $created = collect($results)->where('status', 'created')->count();
                Notification::make()->success()->title(__('wallet_import.completed', [
                    'created' => $created, 'existing' => count($results) - $created,
                ]))->body(__('wallet_import.ids', ['ids' => implode(', ', array_column($results, 'payment_method_id'))]))->send();
            });
    }

    private static function amount(string $field): TextInput
    {
        return TextInput::make($field)->label(__('admin.payment_method.fields.'.$field))
            ->required()->numeric()->minValue(0)->maxValue('9999999999999.99')
            ->rules(['decimal:0,2'])->prefix('$')->default('0');
    }

    /** @return array<string|int,string> */
    private static function targets(User $actor): array
    {
        $ids = $actor->manageableMerchantIds();
        $merchants = Merchant::query()->where('status', true)
            ->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))->pluck('name', 'id')->all();

        return $actor->isPlatformStaff() ? ['system' => __('wallet_import.system')] + $merchants : $merchants;
    }

    /** @return Collection<string,array<string,mixed>> */
    private static function entries(ListPaymentMethods $livewire): Collection
    {
        return collect(json_decode($livewire->walletPreview['json'] ?? '{}', true)['entries'] ?? [])->keyBy('template_tag');
    }
}
