<?php

namespace App\Filament\Support;

use App\Filament\Resources\PaymentMethodResource;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\CryptoWalletAccessService;
use App\Services\PlatformRoleProvisioningService;
use App\Services\WalletReleaseService;
use App\Support\CryptoMainnetRollout;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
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
        return ActionGroup::make([self::devices(), self::pair(channel: true), self::pair(channel: true, replace: true),
            self::stopChannel(pause: true), self::resumeChannel(), self::stopChannel(pause: false),
            self::pair(), self::export(), self::revoke()])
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

    private static function devices(): Action
    {
        return Action::make('walletDevices')
            ->label(__('wallet_access_ui.devices'))->icon('heroicon-o-computer-desktop')
            ->authorize(fn (PaymentMethod $record, CryptoWalletAccessService $service): bool => auth()->user() instanceof User
                && $service->canViewDevices(auth()->user(), $record))
            ->modalHeading(fn (PaymentMethod $record): string => self::assetNetwork($record->config).' · '.__('wallet_access_ui.devices'))
            ->modalDescription(fn (PaymentMethod $record): string => self::channelOwner($record).' · '.__('wallet_access_ui.devices_help'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('wallet_access_ui.close'))
            ->schema(function (PaymentMethod $record, CryptoWalletAccessService $service): array {
                $devices = $service->channelDevices(auth()->user(), $record);
                if ($devices === []) {
                    return [TextEntry::make('empty')->hiddenLabel()->state(__('wallet_access_ui.devices_empty'))];
                }

                return array_map(function (array $device): TextEntry {
                    $mode = match (true) {
                        $device['mode'] === 'automatic' => __('wallet_access_ui.device.automatic'),
                        $device['mode'] === 'manual' => __('wallet_access_ui.device.manual'),
                        $device['merchant_id'] !== null => __('wallet_access_ui.device.readonly', ['id' => $device['merchant_id']]),
                        default => '—',
                    };

                    return TextEntry::make('device_'.$device['id'])
                        ->label(__('wallet_access_ui.device.title', [
                            'device' => self::deviceLabel($device), 'mode' => $mode, 'status' => __('wallet_access_ui.device.'.$device['status']),
                        ]))
                        ->state([
                            __('wallet_access_ui.device.fingerprint', ['value' => $device['fingerprint'] ?? '—']),
                            __('wallet_access_ui.device.times', [
                                'paired' => $device['paired_at'] ?? '—',
                                'expires' => $device['expires_at'] ?? ($device['status'] === 'revoked' ? '—' : __('wallet_access_ui.device.no_expiry')),
                                'seen' => $device['last_seen_at'] ?? '—',
                            ]),
                        ])->listWithLineBreaks();
                }, $devices);
            });
    }

    /** @param array{id:int,device_name:?string} $device */
    private static function deviceLabel(array $device): string
    {
        return '#'.$device['id'].(filled($device['device_name']) ? ' · '.$device['device_name'] : '');
    }

    /** @param array{asset:string,network:string} $config */
    private static function assetNetwork(array $config): string
    {
        return CryptoPaymentMethodTable::asset($config, '-').' · '.__('crypto.finance.networks.'.$config['network']);
    }

    private static function channelOwner(PaymentMethod $method): string
    {
        $owner = $method->isSystemLevel()
            ? __('wallet_access_ui.platform_owner', ['id' => $method->owner_id])
            : __('wallet_access_ui.merchant_owner', ['id' => $method->merchant_id]);

        return $method->method_name.' #'.$method->id.' · '.$owner;
    }

    private static function additionalChannels(bool $channel): CheckboxList
    {
        return CheckboxList::make('additional_method_ids')
            ->label(__('wallet_access_ui.additional'))
            ->helperText(__('wallet_access_ui.additional_help'))
            ->maxItems(4)
            ->options(function (PaymentMethod $record, Get $get, CryptoWalletAccessService $service) use ($channel): array {
                $merchantId = $channel ? null : (int) $get('merchant_id');
                if (! $channel && ! $merchantId) {
                    return [];
                }

                return array_map(fn (PaymentMethod $method): string => self::assetNetwork($method->config).' · '.$method->method_name.' #'.$method->id,
                    $service->pairingCandidates(auth()->user(), $record, $channel, $merchantId));
            })
            ->visible(fn (ListPaymentMethods $livewire, CheckboxList $component): bool => ! $livewire->walletPairingIssued
                && (filled($component->getRawState()) || $component->getOptions() !== []));
    }

    private static function pair(bool $channel = false, bool $replace = false): Action
    {
        $action = $channel
            ? Action::make($replace ? 'replaceWalletDevice' : 'pairWalletChannel')
                ->authorize(fn (PaymentMethod $record, CryptoWalletAccessService $service): bool => auth()->user() instanceof User
                    && $service->canAuthorizeChannel(auth()->user(), $record)
                    && ($replace || $record->wallet_sweep_paused_at === null || ! $service->canResumeChannel(auth()->user(), $record)))
                ->databaseTransaction(false)
                ->schema([
                    ...($replace ? [] : [self::additionalChannels(channel: true)]),
                    TextInput::make('device_name')
                        ->label(__('wallet_access_ui.device_name'))
                        ->helperText(__('wallet_access_ui.device_name_help'))
                        ->maxLength(64)->rules(['string'])
                        ->hidden(fn (ListPaymentMethods $livewire): bool => $livewire->walletPairingIssued),
                    Checkbox::make('include_future_merchants')
                        ->label(__('wallet_access_ui.channel_confirm'))->accepted()->required()
                        ->hidden(fn (PaymentMethod $record, ListPaymentMethods $livewire): bool => ! $record->isSystemLevel() || $livewire->walletPairingIssued),
                    Checkbox::make('confirm_merchant')
                        ->label(__('wallet_access_ui.merchant_confirm'))->accepted()->required()
                        ->hidden(fn (PaymentMethod $record, ListPaymentMethods $livewire): bool => $record->isSystemLevel() || $livewire->walletPairingIssued),
                    Checkbox::make('allow_automatic')
                        ->label(__('wallet_access_ui.channel_auto'))->default(false)->rules(['boolean'])
                        ->hidden(fn (ListPaymentMethods $livewire): bool => $livewire->walletPairingIssued),
                    Checkbox::make('confirm_replacement')
                        ->label(__('wallet_access_ui.replace_confirm'))->accepted()->required()
                        ->hidden(fn (ListPaymentMethods $livewire): bool => ! $replace || $livewire->walletPairingIssued),
                    FinanceSecurity::codeField()->hidden(fn (ListPaymentMethods $livewire): bool => $livewire->walletPairingIssued),
                ])
                ->label(__($replace ? 'wallet_access_ui.replace' : 'wallet_access_ui.channel_pair'))
                ->icon($replace ? 'heroicon-o-arrow-path' : 'heroicon-o-key')
                ->color($replace ? 'warning' : 'primary')
                ->modalDescription(fn (PaymentMethod $record): string => __($replace ? 'wallet_access_ui.replace_help' : 'wallet_access_ui.channel_help',
                    ['name' => self::channelOwner($record)]))
            : self::readAction('pairWallet', Permissions::CRYPTO_WALLET_PAIR)
                ->label(__('wallet_access_ui.pair'))->icon('heroicon-o-device-phone-mobile')
                ->modalDescription(fn (PaymentMethod $record): string => self::channelOwner($record).' · '.__('wallet_access_ui.pair_help'));

        return $action
            ->modalHeading(fn (Action $action, PaymentMethod $record): string => self::assetNetwork($record->config).' · '.$action->getLabel())
            ->modalSubmitActionLabel(__($replace ? 'wallet_access_ui.replace_issue' : 'wallet_access_ui.issue'))
            ->modalCancelActionLabel(__('wallet_access_ui.close'))
            ->modalSubmitAction(fn (Action $action, ListPaymentMethods $livewire): Action|bool => $livewire->walletPairingIssued ? false : $action)
            ->modalContentFooter(fn (): View => view('filament.resources.payment-method-resource.wallet-pairing', [
                'walletOrigin' => CryptoMainnetRollout::walletOrigin(),
            ]))
            ->mountUsing(function (ListPaymentMethods $livewire, Schema $schema): void {
                $livewire->walletPairingIssued = false;
                $schema->fill();
            })
            ->action(function (Action $action, PaymentMethod $record, array $data, Schema $schema, ListPaymentMethods $livewire, CryptoWalletAccessService $service) use ($channel, $replace): void {
                if ($livewire->walletPairingIssued) {
                    $action->cancel();
                }
                $expiresAt = now()->timestamp + CryptoWalletAccessService::PAIRING_LIFETIME_SECONDS;
                try {
                    $payload = $channel
                        ? $service->pairChannel(auth()->user(), $record, $data['mfa_code'],
                            ($data[$record->isSystemLevel() ? 'include_future_merchants' : 'confirm_merchant'] ?? false) === true,
                            allowAutomatic: ($data['allow_automatic'] ?? false) === true, replaceDevice: $replace,
                            deviceName: $data['device_name'] ?? null, additionalMethodIds: $data['additional_method_ids'] ?? [])
                        : $service->pair(auth()->user(), $record, (int) $data['merchant_id'], $data['mfa_code'],
                            additionalMethodIds: $data['additional_method_ids'] ?? []);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                $schema->fill($channel ? [] : ['merchant_id' => $data['merchant_id'], 'mfa_code' => null]);
                $livewire->walletPairingIssued = true;
                $package = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
                $channels = array_map(fn (array $pair): string => self::assetNetwork($pair['binding']).' · #'.$pair['binding']['method_id'],
                    $package['pairings'] ?? [$package]);
                $grant = $channel
                    ? __(($data['allow_automatic'] ?? false) === true ? 'wallet_access_ui.device.automatic' : 'wallet_access_ui.device.manual')
                    : __('wallet_access_ui.device.readonly', ['id' => $data['merchant_id']]);
                $livewire->dispatch('wallet-pairing-issued', payload: $payload, channels: $channels, grant: $grant, expiresAt: $expiresAt);
                $action->halt();
            });
    }

    private static function resumeChannel(): Action
    {
        return Action::make('resumeWalletChannel')
            ->label(__('wallet_access_ui.channel_resume'))->color('warning')->icon('heroicon-o-play-circle')
            ->authorize(fn (PaymentMethod $record, CryptoWalletAccessService $service): bool => auth()->user() instanceof User
                && $service->canResumeChannel(auth()->user(), $record))
            ->databaseTransaction(false)
            ->requiresConfirmation()
            ->modalDescription(fn (PaymentMethod $record): string => __('wallet_access_ui.channel_resume_help', [
                'name' => $record->method_name.' #'.$record->id,
                'mode' => __('wallet_access_ui.device.'.$record->wallet_channel_pairing),
            ]))
            ->modalSubmitActionLabel(__('wallet_access_ui.channel_resume'))
            ->schema([
                TextEntry::make('paused_device')->hiddenLabel()->listWithLineBreaks()
                    ->state(function (PaymentMethod $record, CryptoWalletAccessService $service): array {
                        $device = collect($service->channelDevices(auth()->user(), $record))->firstWhere('status', 'paused');

                        return $device ? [
                            self::deviceLabel($device),
                            __('wallet_access_ui.device.fingerprint', ['value' => $device['fingerprint'] ?? '—']),
                        ] : [__('wallet_access.resume_invalid')];
                    }),
                FinanceSecurity::codeField(),
            ])
            ->action(function (PaymentMethod $record, array $data, Schema $schema, CryptoWalletAccessService $service): void {
                try {
                    $service->resumeChannel(auth()->user(), $record, $data['mfa_code']);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                Notification::make()->success()->title(__('wallet_access_ui.channel_resumed'))->send();
            });
    }

    private static function stopChannel(bool $pause): Action
    {
        $label = __($pause ? 'wallet_access_ui.channel_pause' : 'wallet_access_ui.channel_revoke');

        return Action::make($pause ? 'pauseWalletChannel' : 'revokeWalletChannel')
            ->label($label)->color('danger')->icon($pause ? 'heroicon-o-pause-circle' : 'heroicon-o-no-symbol')
            ->authorize(fn (PaymentMethod $record, CryptoWalletAccessService $service): bool => auth()->user() instanceof User
                && (! $pause || $record->wallet_sweep_paused_at === null) && $service->canStopChannel(auth()->user(), $record))
            ->databaseTransaction(false)
            ->requiresConfirmation()
            ->modalDescription(fn (PaymentMethod $record): string => __($pause ? 'wallet_access_ui.channel_pause_help' : 'wallet_access_ui.channel_revoke_help',
                ['name' => $record->method_name]))
            ->modalSubmitActionLabel($label)
            ->schema([FinanceSecurity::codeField()])
            ->action(function (PaymentMethod $record, array $data, Schema $schema, CryptoWalletAccessService $service) use ($pause): void {
                try {
                    $count = $pause
                        ? $service->pauseChannel(auth()->user(), $record, $data['mfa_code'])
                        : $service->revokeChannel(auth()->user(), $record, $data['mfa_code']);
                } catch (ValidationException $exception) {
                    GeneratePurchaseOrderAction::throwSchemaValidationException($exception, $schema);
                }

                Notification::make()->success()->title(__($pause ? 'wallet_access_ui.channel_paused' : 'wallet_access_ui.revoked', ['count' => $count]))->send();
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
        $pair = $permission === Permissions::CRYPTO_WALLET_PAIR;
        $issued = fn (ListPaymentMethods $livewire): bool => $pair && $livewire->walletPairingIssued;

        return Action::make($name)
            ->authorize(fn (PaymentMethod $record, CryptoWalletAccessService $service): bool => $record->payment_type === 'crypto'
                && auth()->user() instanceof User && $service->canAccess(auth()->user(), $record, $permission))
            ->databaseTransaction(false)
            ->schema([
                Select::make('merchant_id')
                    ->label(__('wallet_access_ui.merchant'))
                    ->options(fn (PaymentMethod $record, CryptoWalletAccessService $service): array => $service->merchants(auth()->user(), $record))
                    ->default(fn (PaymentMethod $record): ?int => $record->merchant_id)
                    ->live(condition: $pair)
                    ->afterStateUpdated($pair ? fn (Set $set): mixed => $set('additional_method_ids', []) : null)
                    ->disabled(fn (PaymentMethod $record, ListPaymentMethods $livewire): bool => $record->merchant_id !== null || $issued($livewire))
                    ->dehydrated()->required()->searchable(),
                ...($pair ? [self::additionalChannels(channel: false)] : []),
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
