<?php

namespace App\Filament\Support;

use App\Exceptions\BalanceOperationException;
use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\BitcoinXpubAuthorizationService;
use App\Support\BitcoinXpubCheckout;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

final class BitcoinXpubAuthorizationAction
{
    public static function manualBitcoin(PaymentMethod $method): bool
    {
        return $method->payment_type === 'crypto' && ! $method->hasWalletBinding(usePreloaded: true)
            && ($method->config['network'] ?? null) === 'bitcoin-mainnet' && ($method->config['asset'] ?? null) === 'BTC';
    }

    public static function make(): Action
    {
        return Action::make('authorizeBitcoinXpub')
            ->label(__('crypto.xpub.title'))->icon('heroicon-o-key')
            ->authorize(function (PaymentMethod $record): bool {
                $actor = auth()->user();

                return Filament::getCurrentPanel()?->getId() === 'admin' && $actor instanceof User
                    && $actor->status && $actor->is_super_admin && $actor->merchant_id === null
                    && ! $record->trashed() && PaymentMethodResource::canEdit($record)
                    && (self::manualBitcoin($record) || $record->wallet_xpub_grant);
            })
            ->modalDescription(fn (PaymentMethod $record): string => __('crypto.xpub.help', ['code' => $record->method_code]))
            ->modalSubmitActionLabel(__('crypto.xpub.confirm'))
            ->schema([
                Select::make('merchant_id')
                    ->label(__('admin.payment_method.fields.merchant'))
                    ->options(fn (PaymentMethod $record): array => self::merchants($record))
                    ->default(fn (PaymentMethod $record, ListPaymentMethods $livewire): ?int => $record->merchant_id ?? $livewire->financialMerchant?->id)
                    ->searchable()->live()->required()->rules(['integer']),
                TextEntry::make('authorization')
                    ->label(__('crypto.xpub.current'))
                    ->state(function (Get $get, PaymentMethod $record): string {
                        $id = (int) $get('merchant_id');

                        return __('crypto.xpub.'.match (true) {
                            ! $id => 'select',
                            BitcoinXpubCheckout::configuredScope($id, $record) !== null => 'authorized',
                            in_array($id, BitcoinXpubCheckout::authorizedMerchantIds($record->id), true) => 'stale',
                            default => 'unauthorized',
                        });
                    }),
                Radio::make('operation')->label(__('crypto.xpub.operation'))
                    ->options(fn (PaymentMethod $record): array => self::manualBitcoin($record)
                        ? ['enable' => __('crypto.xpub.enable'), 'revoke' => __('crypto.xpub.revoke')]
                        : ['revoke' => __('crypto.xpub.revoke')])
                    ->inline()->required(),
                FinanceSecurity::codeField(),
            ])
            ->action(function (array $data, PaymentMethod $record, Schema $schema, BitcoinXpubAuthorizationService $service): void {
                $enabled = $data['operation'] === 'enable';
                try {
                    $service->setEnabled(auth()->user(), $record, (int) $data['merchant_id'], $enabled, $data['mfa_code']);
                } catch (BalanceOperationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException(
                        ValidationException::withMessages(['mfa_code' => $exception->getMessage()]), $schema);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }
                Notification::make()->success()->title(__('crypto.xpub.'.($enabled ? 'enabled' : 'revoked')))->send();
            });
    }

    /** Include earlier grants so a disabled or unassigned merchant can still be revoked.
     * @return array<int,string>
     */
    private static function merchants(PaymentMethod $record): array
    {
        $current = $record->isSystemLevel() ? $record->assignedMerchants()->pluck('merchants.id')->all() : [$record->merchant_id];
        $grants = BitcoinXpubCheckout::authorizedMerchantIds($record->id);

        return Merchant::withTrashed()->whereIn('id', [...$current, ...$grants])->orderBy('name')->get(['id', 'name'])
            ->mapWithKeys(fn (Merchant $merchant): array => [$merchant->id => $merchant->name.' #'.$merchant->id])
            ->all();
    }
}
