<?php

namespace App\Filament\Support;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\CryptoWalletAccessService;
use App\Services\PlatformRoleProvisioningService;
use App\Services\WalletReleaseService;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class WalletAccessAction
{
    public static function canViewGuide(): bool
    {
        $actor = auth()->user();

        return $actor instanceof User && $actor->status && PaymentMethodResource::canViewAny();
    }

    public static function custodyNotice(User $actor): string
    {
        $role = match (true) {
            $actor->is_super_admin => 'super',
            $actor->isMerchantManager() => 'agent',
            default => 'merchant',
        };

        return __('wallet_access_ui.guide.custody.'.$role);
    }

    public static function guide(): Action
    {
        return Action::make('walletSweepGuide')
            ->label(__('wallet_access_ui.guide.title'))
            ->icon('heroicon-o-book-open')->color('gray')
            ->authorize(fn (): bool => self::canViewGuide())
            ->modalWidth('3xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('wallet_access_ui.close'))
            ->modalContent(function (WalletReleaseService $releases): View {
                $release = $releases->current();

                return view('filament.resources.payment-method-resource.wallet-guide', [
                    'custody' => self::custodyNotice(auth()->user()),
                    'release' => $release,
                    'dev' => config('wallet-release.channel') === 'dev',
                    'buildStatus' => $releases->buildStatus($release['version'] ?? null),
                    'panel' => Filament::getCurrentOrDefaultPanel(),
                ]);
            });
    }

    public static function make(): ActionGroup
    {
        return ActionGroup::make([self::pair(), self::export(), self::revoke()])
            ->label(__('wallet_access_ui.title'))->icon('heroicon-o-wallet')->link();
    }

    public static function permissions(): Action
    {
        return Action::make('walletPermissions')
            ->label(__('wallet_access_ui.permissions'))
            ->icon('heroicon-o-key')
            ->authorize(fn (User $record): bool => Filament::getCurrentPanel()?->getId() === 'admin'
                && auth()->user()?->is_super_admin && auth()->user()->status && $record->isMerchantManager())
            ->databaseTransaction(false)
            ->modalDescription(__('wallet_access_ui.permissions_help'))
            ->fillForm(fn (User $record): array => [
                'permissions' => $record->permissions()->whereIn('name', Permissions::wallet())->pluck('name')->all(),
            ])
            ->schema([
                CheckboxList::make('permissions')
                    ->label(__('admin.role_permissions.permissions_label'))
                    ->options(collect(Permissions::wallet())->mapWithKeys(fn (string $name): array => [
                        $name => __('admin.role_permissions.permissions.'.str_replace('.', '_', $name)),
                    ])->all()),
                FinanceSecurity::codeField(),
            ])
            ->action(function (User $record, array $data, Schema $schema, PlatformRoleProvisioningService $service): void {
                try {
                    $service->syncWalletPermissions(auth()->user(), $record, $data);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                Notification::make()->success()->title(__('wallet_access_ui.saved'))->send();
            });
    }

    private static function pair(): Action
    {
        return self::readAction('pairWallet', Permissions::CRYPTO_WALLET_PAIR)
            ->label(__('wallet_access_ui.pair'))->icon('heroicon-o-device-phone-mobile')
            ->modalDescription(__('wallet_access_ui.pair_help'))
            ->modalSubmitActionLabel(__('wallet_access_ui.issue'))
            ->modalCancelActionLabel(__('wallet_access_ui.close'))
            ->modalSubmitAction(fn (Action $action, ListPaymentMethods $livewire): Action|bool => $livewire->walletPairingIssued ? false : $action)
            ->modalContentFooter(view('filament.resources.payment-method-resource.wallet-pairing'))
            ->mountUsing(function (ListPaymentMethods $livewire, Schema $schema): void {
                $livewire->walletPairingIssued = false;
                $schema->fill();
            })
            ->action(function (Action $action, PaymentMethod $record, array $data, Schema $schema, ListPaymentMethods $livewire, CryptoWalletAccessService $service): void {
                if ($livewire->walletPairingIssued) {
                    $action->cancel();
                }
                try {
                    $payload = $service->pair(auth()->user(), $record, (int) $data['merchant_id'], $data['mfa_code']);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                $schema->fill(['merchant_id' => $data['merchant_id'], 'mfa_code' => null]);
                $livewire->walletPairingIssued = true;
                $livewire->dispatch('wallet-pairing-issued', payload: $payload);
                $action->halt();
            });
    }

    private static function export(): Action
    {
        return self::readAction('exportWallet', Permissions::CRYPTO_WALLET_EXPORT)
            ->label(__('wallet_access_ui.export'))->icon('heroicon-o-arrow-down-tray')
            ->modalDescription(__('wallet_access_ui.export_help'))
            ->modalSubmitActionLabel(__('wallet_access_ui.download'))
            ->action(function (PaymentMethod $record, array $data, Schema $schema, CryptoWalletAccessService $service): StreamedResponse {
                try {
                    $json = $service->export(auth()->user(), $record, (int) $data['merchant_id'], $data['mfa_code']);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                return response()->streamDownload(static function () use ($json): void {
                    echo $json;
                }, 'sscpay-wallet-addresses.json', ['Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store']);
            });
    }

    private static function readAction(string $name, string $permission): Action
    {
        $issued = fn (ListPaymentMethods $livewire): bool => $permission === Permissions::CRYPTO_WALLET_PAIR && $livewire->walletPairingIssued;

        return Action::make($name)
            ->authorize(fn (PaymentMethod $record, CryptoWalletAccessService $service): bool => $record->payment_type === 'crypto'
                && auth()->user() instanceof User && $service->canAccess(auth()->user(), $record, $permission))
            ->databaseTransaction(false)
            ->schema([
                Select::make('merchant_id')
                    ->label(__('wallet_access_ui.merchant'))
                    ->options(fn (PaymentMethod $record, CryptoWalletAccessService $service): array => $service->merchants(auth()->user(), $record))
                    ->default(fn (PaymentMethod $record): ?int => $record->merchant_id)
                    ->disabled(fn (PaymentMethod $record, ListPaymentMethods $livewire): bool => $record->merchant_id !== null || $issued($livewire))
                    ->dehydrated()->required()->searchable(),
                FinanceSecurity::codeField()->hidden($issued),
            ]);
    }

    private static function revoke(): Action
    {
        return Action::make('revokeWallet')
            ->label(__('wallet_access_ui.revoke'))->icon('heroicon-o-no-symbol')->color('danger')
            ->authorize(fn (PaymentMethod $record, CryptoWalletAccessService $service): bool => $record->payment_type === 'crypto'
                && auth()->user() instanceof User && $service->canRevoke(auth()->user(), $record))
            ->databaseTransaction(false)
            ->requiresConfirmation()
            ->modalDescription(__('wallet_access_ui.revoke_help'))
            ->modalSubmitActionLabel(__('wallet_access_ui.revoke'))
            ->schema([
                Select::make('merchant_id')->label(__('wallet_access_ui.scope'))
                    ->visible(fn (PaymentMethod $record): bool => $record->isSystemLevel() && $record->owner_id === auth()->id())
                    ->options(fn (PaymentMethod $record, CryptoWalletAccessService $service): array => $service->revocationTargets(auth()->user(), $record) + ['all' => __('wallet_access_ui.all')])
                    ->required(),
                FinanceSecurity::codeField(),
            ])
            ->action(function (PaymentMethod $record, array $data, Schema $schema, CryptoWalletAccessService $service): void {
                try {
                    $target = $data['merchant_id'] ?? 'all';
                    $count = $service->revoke(auth()->user(), $record, $data['mfa_code'], $target === 'all' ? null : (int) $target);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                Notification::make()->success()->title(__('wallet_access_ui.revoked', ['count' => $count]))->send();
            });
    }
}
