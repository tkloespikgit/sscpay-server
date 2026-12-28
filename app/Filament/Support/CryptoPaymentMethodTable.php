<?php

namespace App\Filament\Support;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Services\CryptoWalletAccessService;
use App\Support\CryptoNetworkPolicy;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

final class CryptoPaymentMethodTable
{
    public static function withWalletStatus(Builder $query, ?Merchant $merchant): Builder
    {
        $binding = DB::table('crypto_wallet_bindings')->whereColumn('payment_method_id', 'payment_methods.id');
        $grant = CryptoWalletAccessService::activeDevices()
            ->whereColumn('payment_method_id', 'payment_methods.id')
            ->whereIn('sweep_mode', ['manual', 'automatic'])
            ->where(fn (Query $scope): Query => $scope
                ->whereColumn('merchant_id', 'payment_methods.merchant_id')
                ->orWhere(fn (Query $channel): Query => $channel->whereNull('payment_methods.merchant_id')
                    ->whereNull('merchant_id')->whereColumn('actor_id', 'payment_methods.owner_id')))
            ->orderByDesc('paired_at')->orderByDesc('id')->limit(1);
        $scope = DB::table('crypto_btc_xpub_authorizations')->whereColumn('payment_method_id', 'payment_methods.id')
            ->whereNull('revoked_at')->select('scope')->limit(1);
        $anyGrant = (clone $scope)->select('id');
        if ($merchant) {
            $scope->where('merchant_id', $merchant->id);
        } else {
            $scope->whereColumn('merchant_id', 'payment_methods.merchant_id');
        }

        return $query->with(['owner:id,name,merchant_id,is_super_admin,status', 'merchant:id,name,owner_id,status', 'configMap:id,is_active,payment_type'])
            ->addSelect([
                'wallet_binding_id' => (clone $binding)->select('id'),
                'wallet_binding_environment' => (clone $binding)->select('environment'),
                'wallet_sweep_paused_at' => (clone $binding)->select('sweep_paused_at'),
                'wallet_channel_pairing' => (clone $grant)->selectRaw("case when paired_at is null then 'pending' else sweep_mode end"),
                'wallet_channel_actor_id' => (clone $grant)->select('actor_id'),
                'wallet_xpub_scope' => $scope,
                'wallet_xpub_grant' => $anyGrant,
            ]);
    }

    /** @return list<TextColumn> */
    public static function columns(): array
    {
        $status = new WalletCheckoutStatus;
        $staff = auth()->user()->isPlatformStaff();

        return [
            TextColumn::make('method_name')
                ->label(__('admin.payment_method.fields.method_name'))
                ->searchable(['method_name', 'display_name', 'method_code'])
                ->description(fn (PaymentMethod $record): string => $record->method_code)
                ->wrap()->weight('medium'),
            TextColumn::make('wallet_asset')
                ->label(__('crypto.methods.asset'))
                ->state(fn (PaymentMethod $record): string => self::asset($record->config ?? []))
                ->badge()
                ->color(fn (PaymentMethod $record): string => str_ends_with($record->config['network'] ?? '', '-mainnet') ? 'primary' : 'warning')
                ->description(fn (PaymentMethod $record): string => __('crypto.finance.networks')[$record->config['network'] ?? ''] ?? '—'),
            TextColumn::make('wallet_owner')
                ->label(__('crypto.methods.owner'))
                ->state(fn (PaymentMethod $record): string => __('crypto.methods.'.match (true) {
                    ! $record->isSystemLevel() => 'merchant',
                    (bool) $record->owner?->isMerchantManager() => 'agent',
                    default => 'platform',
                }))
                ->description(fn (PaymentMethod $record): ?string => $staff
                    ? ($record->isSystemLevel() ? $record->owner?->name : $record->merchant?->name)
                    : ($record->isSystemLevel() ? __('crypto.methods.assigned') : __('crypto.methods.own')))
                ->wrap(),
            TextColumn::make('wallet_assignment')
                ->label(__('crypto.methods.assignment'))
                ->visible($staff)
                ->state(fn (PaymentMethod $record): string => $record->isSystemLevel()
                    ? __('crypto.methods.count', ['count' => $record->assigned_merchants_count])
                    : __('crypto.methods.own'))
                ->description(fn (PaymentMethod $record): ?string => $record->isSystemLevel() ? __('crypto.wallet_checkout.managed') : null)
                ->wrap(),
            TextColumn::make('wallet_checkout')
                ->label(__('crypto.methods.checkout'))
                ->state(fn (PaymentMethod $record, ListPaymentMethods $livewire): string => $status->checkout($record, $livewire->financialMerchant))
                ->formatStateUsing(fn (string $state): string => __('crypto.methods.'.match ($state) {
                    'ready', 'testnet' => 'enabled',
                    'disabled' => 'disabled',
                    'filter' => 'by_merchant',
                    default => 'blocked',
                }))
                ->badge()->color(fn (string $state): string => match ($state) {
                    'ready', 'testnet' => 'success',
                    'disabled', 'filter' => 'gray',
                    default => 'warning',
                })
                ->description(fn (string $state): string => __('crypto.wallet_checkout.'.$state))
                ->tooltip(__('crypto.methods.check'))
                ->action(Action::make('verifyWalletCheckout')
                    ->label(__('crypto.methods.check'))
                    ->authorize(fn (): bool => PaymentMethodResource::canViewAny())
                    ->modalDescription(fn (PaymentMethod $record, ListPaymentMethods $livewire): string => $status->verify($record, $livewire->financialMerchant))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('wallet_access_ui.close')))
                ->wrap(),
            TextColumn::make('wallet_sweep')
                ->label(__('crypto.methods.sweep'))
                ->state(fn (PaymentMethod $record): string => $status->pairing($record))
                ->formatStateUsing(fn (string $state): string => __('crypto.wallet_checkout.'.$state))
                ->color(fn (string $state): string => match ($state) {
                    'channel_automatic', 'channel_paired' => 'success',
                    'channel_pending', 'channel_paused' => 'warning',
                    default => 'gray',
                })
                ->description(fn (PaymentMethod $record): ?string => $status->sweep($record))
                ->wrap(),
            TextColumn::make('display_name')->label(__('admin.payment_method.fields.display_name'))
                ->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    public static function assetFilter(): SelectFilter
    {
        $pairs = CryptoNetworkPolicy::MAINNET_ASSETS + CryptoNetworkPolicy::TESTNET_ASSETS;
        $options = [];
        foreach (array_keys($pairs) as $key) {
            [$network, $asset] = explode(':', $key);
            $options[$key] = $asset.' · '.__('crypto.finance.networks.'.$network);
        }

        return SelectFilter::make('wallet_asset')->label(__('crypto.methods.asset'))->options($options)
            ->query(function (Builder $query, array $data) use ($options): Builder {
                $value = $data['value'] ?? null;
                if (blank($value)) {
                    return $query;
                }
                if (! is_string($value) || ! isset($options[$value])) {
                    return $query->whereRaw('1 = 0');
                }
                [$network, $asset] = explode(':', $value);

                return $query->where('payment_methods.config->network', $network)->where('payment_methods.config->asset', $asset);
            });
    }

    public static function ownerFilter(): SelectFilter
    {
        return SelectFilter::make('ownership')->label(__('crypto.methods.owner'))
            ->options([
                'platform' => __('crypto.methods.platform'),
                'agent' => __('crypto.methods.agent'),
                'merchant' => __('crypto.methods.merchant'),
            ])
            ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                'platform' => $query->whereNull('payment_methods.merchant_id')
                    ->whereDoesntHave('owner', fn (Builder $owner): Builder => $owner->whereNull('merchant_id')->where('is_super_admin', false)),
                'agent' => $query->whereNull('payment_methods.merchant_id')
                    ->whereHas('owner', fn (Builder $owner): Builder => $owner->whereNull('merchant_id')->where('is_super_admin', false)),
                'merchant' => $query->whereNotNull('payment_methods.merchant_id'),
                default => $query,
            });
    }

    /** @param array{asset?:string,network?:string} $config */
    public static function asset(array $config, string $separator = ' · '): string
    {
        $asset = $config['asset'] ?? '—';
        if ($asset !== 'USDT') {
            return $asset;
        }

        return 'USDT'.$separator.(str_starts_with($config['network'] ?? '', 'tron-') ? 'TRC20' : 'ERC20');
    }
}
