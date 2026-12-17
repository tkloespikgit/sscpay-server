<?php

namespace App\Filament\Resources;

use App\Exceptions\BalanceOperationException;
use App\Filament\Resources\MerchantResource\Pages;
use App\Filament\Resources\MerchantResource\RelationManagers\PaymentSettingsRelationManager;
use App\Filament\Support\FinanceSecurity;
use App\Filament\Support\MerchantPaymentSettingsForm;
use App\Models\Application;
use App\Models\Merchant;
use App\Models\PaymentGroup;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\MerchantPaymentSettingsService;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Uri;

/**
 * 平台超级管理员和商户级管理员能看到 / 操作这个 Resource（canViewAny 里做判断），
 * 普通商户用户看不到。商户级管理员只能看到/编辑自己 owner_id 名下的商户
 * （getEloquentQuery() 限定），不能删除商户、不能把商户重新指派给别人。
 *
 * 商户是财务/权限的根节点（orders.merchant_id 是 restrictOnDelete），
 * 只要还有订单/用户挂在这个商户下，数据库层面就无法物理删除——
 * 这里不需要额外处理，Filament 默认的 DeleteAction 走的是模型的
 * SoftDeletes（软删除），不会触碰 forceDelete()。
 *
 * 国际化说明：所有面向用户的文案都通过 __() 读取 lang/{locale}/ 下的语言文件，
 * 代码注释保持中文不翻译（这是给维护这套代码的开发者看的，不是终端用户界面）。
 */
class MerchantResource extends Resource
{
    protected static ?string $model = Merchant::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static string|\UnitEnum|null $navigationGroup = null;

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.platform');
    }

    public static function getModelLabel(): string
    {
        return __('admin.merchant.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.merchant.model_label_plural');
    }

    public static function form(Schema $schema): Schema
    {
        $isViewerSuperAdmin = (bool) auth()->user()?->is_super_admin;

        return $schema->components([
            Section::make(__('admin.merchant.sections.basic_info'))->schema([
                Select::make('owner_id')
                    ->label(__('admin.merchant.fields.owner'))
                    ->helperText(__('admin.merchant.help.owner'))
                    ->visible($isViewerSuperAdmin)
                    ->options(fn () => User::query()->whereNull('merchant_id')->where('is_super_admin', false)->pluck('name', 'id'))
                    ->searchable()
                    ->placeholder(__('admin.merchant.placeholders.owner_platform')),
                TextInput::make('name')->label(__('admin.merchant.fields.name'))->required()->maxLength(100),
                Select::make('timezone')
                    ->label(__('admin.merchant.fields.timezone'))
                    ->options(fn () => collect(\DateTimeZone::listIdentifiers())->mapWithKeys(fn (string $tz) => [$tz => $tz])->all())
                    ->searchable()
                    ->default(fn () => (string) config('app.timezone', 'UTC'))
                    ->helperText(__('admin.merchant.help.timezone')),
                Toggle::make('status')->label(__('admin.merchant.fields.status'))->default(true)->inline(false),
                // 商户归属哪个商户级管理员，只有真超管能看/能改（用来重新指派归属）；
                // 商户级管理员自己建的商户，归属在 CreateMerchant 页面里自动落成自己，不需要也不允许在这里选。
                MerchantPaymentSettingsForm::defaultsSection(),

                Textarea::make('remark')->label(__('admin.merchant.fields.remark'))->rows(3)->columnSpanFull(),

            ])->columns(2)->columnSpanFull(),

        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('admin.merchant.fields.name'))->searchable(),
                IconColumn::make('status')->label(__('admin.merchant.fields.status'))->boolean(),
                // 归属的商户级管理员，只有真超管需要看这一列（商户级管理员自己看到的
                // 列表本来就已经被 getEloquentQuery() 限定成自己名下的商户）。
                TextColumn::make('owner.name')->label(__('admin.merchant.fields.owner'))
                    ->visible(fn () => (bool) auth()->user()?->is_super_admin)
                    ->placeholder(__('admin.merchant.placeholders.owner_platform')),
                TextColumn::make('balance')->label(__('settlement.balances.total'))->money('usd')->sortable(),
                TextColumn::make('reserve_balance')->label(__('settlement.balances.reserve'))
                    ->state(fn (Merchant $record): string => $record->reserveBalance())->money('usd'),
                TextColumn::make('available_balance')->label(__('settlement.balances.available'))
                    ->state(fn (Merchant $record): string => $record->availableBalance())->money('usd'),
                TextColumn::make('pending_withdrawal_balance')->label(__('settlement.balances.pending_withdrawal'))
                    ->state(fn (Merchant $record): string => $record->pendingWithdrawalBalance())->money('usd'),
                TextColumn::make('pending_settlement_balance')->label(__('settlement.balances.pending_settlement'))->money('usd')->toggleable(),
                TextColumn::make('applications_count')->counts('applications')->label(__('admin.merchant.fields.applications_count')),
                TextColumn::make('created_at')->label(__('admin.merchant.fields.created_at'))->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('owner_id')
                    ->label(__('admin.merchant.fields.owner'))
                    ->visible(fn (): bool => (bool) auth()->user()?->is_super_admin)
                    ->options(fn (): array => ['platform' => __('admin.merchant.placeholders.owner_platform')]
                        + User::query()->whereIn('id', Merchant::query()->select('owner_id'))->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'platform' => $query->whereNull('owner_id'),
                        default => $query->where('owner_id', $data['value']),
                    }),
                TernaryFilter::make('status')->label(__('admin.merchant.fields.status')),
            ])
            ->recordActions([
                static::integrationInfoAction(),
                EditAction::make(),
                static::adjustBalanceAction(),
                static::requestWithdrawalAction(),
                DeleteAction::make(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    protected static function integrationInfoAction(): Action
    {
        return Action::make('merchantIntegrationInfo')
            ->label(__('admin.merchant.integration.action'))
            ->icon('heroicon-o-key')
            ->authorize(function (?Merchant $record): bool {
                $user = auth()->user();

                return $record !== null && $user instanceof User && $user->status && $user->isPlatformStaff()
                    && static::canViewAny() && ApplicationResource::canViewAny() && PaymentGroupResource::canViewAny();
            })
            ->modal()
            ->modalHeading(fn (Merchant $record): string => __('admin.merchant.integration.heading', ['merchant' => $record->name]))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('filament-actions::view.single.modal.actions.close.label'))
            ->schema(function (Action $action, ?Merchant $record): array {
                if (! $action->isAuthorized() || ! static::canEdit($record)) {
                    return [];
                }

                $apiRoot = static::merchantApiRoot();
                $inactive = __('admin.merchant.integration.inactive_suffix');
                $applications = $record->applications()->orderBy('id')->get(['name', 'app_id', 'api_key', 'status'])
                    ->map(fn (Application $app): array => [
                        'name' => $app->name.($app->status ? '' : $inactive),
                        'app_id' => $app->app_id,
                        'api_key' => $app->api_key,
                    ]);
                $paymentGroups = $record->paymentGroups()->orderBy('id')->get(['group_name', 'group_key', 'is_active'])
                    ->map(fn (PaymentGroup $group): array => [
                        'group_name' => $group->group_name.($group->is_active ? '' : $inactive),
                        'group_key' => $group->group_key,
                    ]);

                return [
                    TextEntry::make('api_root')
                        ->label(__('admin.merchant.integration.api_root'))
                        ->state($apiRoot)->copyable()
                        ->afterLabel([static::copyIntegrationInfoAction($record, $apiRoot, $applications, $paymentGroups)]),
                    RepeatableEntry::make('applications')
                        ->label(__('admin.application.model_label_plural'))
                        ->placeholder(__('admin.merchant.integration.no_applications'))
                        ->state($applications)
                        ->table([
                            TableColumn::make(__('admin.application.fields.name')),
                            TableColumn::make(__('admin.application.fields.app_id')),
                            TableColumn::make(__('admin.application.fields.api_key')),
                        ])
                        ->schema([
                            TextEntry::make('name'),
                            TextEntry::make('app_id')->copyable(),
                            TextEntry::make('api_key')->copyable(),
                        ]),
                    RepeatableEntry::make('paymentGroups')
                        ->label(__('admin.payment_group.model_label_plural'))
                        ->placeholder(__('admin.merchant.integration.no_payment_groups'))
                        ->state($paymentGroups)
                        ->table([
                            TableColumn::make(__('admin.payment_group.fields.group_name')),
                            TableColumn::make(__('admin.payment_group.fields.group_key')),
                        ])
                        ->schema([
                            TextEntry::make('group_name'),
                            TextEntry::make('group_key')->copyable(),
                        ]),
                ];
            });
    }

    /**
     * @param  Collection<int, array{name: string, app_id: string, api_key: string}>  $applications
     * @param  Collection<int, array{group_name: string, group_key: string}>  $paymentGroups
     */
    protected static function copyIntegrationInfoAction(Merchant $merchant, string $apiRoot, Collection $applications, Collection $paymentGroups): Action
    {
        $text = implode("\n", [
            __('admin.merchant.integration.heading', ['merchant' => $merchant->name]),
            __('admin.merchant.integration.copy_api_root', ['url' => $apiRoot]),
            '',
            __('admin.application.model_label_plural'),
            $applications->isEmpty() ? __('admin.merchant.integration.no_applications') : $applications
                ->map(fn (array $app): string => __('admin.merchant.integration.copy_application', $app))->implode("\n\n"),
            '',
            __('admin.payment_group.model_label_plural'),
            $paymentGroups->isEmpty() ? __('admin.merchant.integration.no_payment_groups') : $paymentGroups
                ->map(fn (array $group): string => __('admin.merchant.integration.copy_group', $group))->implode("\n\n"),
        ]);

        return Action::make('copyMerchantIntegrationInfo')
            ->label(__('admin.merchant.integration.copy_all'))
            ->button()
            ->icon('heroicon-o-clipboard-document')
            ->extraAttributes([
                'data-integration-text' => e($text),
                'data-copied' => e(__('admin.merchant.integration.copied')),
                'data-copy-failed' => e(__('admin.merchant.integration.copy_failed')),
            ])
            ->alpineClickHandler(<<<'JS'
                (async () => {
                    let message = $el.dataset.copied;
                    try {
                        await navigator.clipboard.writeText($el.dataset.integrationText);
                    } catch {
                        message = $el.dataset.copyFailed;
                    }
                    $tooltip(message, { theme: $store.theme, timeout: 3000 });
                })()
                JS);
    }

    protected static function merchantApiRoot(): string
    {
        $url = Uri::of(config('app.url'));
        $domain = trim((string) config('app.api_domain'));

        if ($domain !== '') {
            $url = Uri::of(str_contains($domain, '://') ? $domain : $url->scheme().'://'.$domain);
        }

        return $url->scheme().'://'.$url->withUser(null)->authority();
    }

    /**
     * 人工调整某商户余额（增/减）。需要 balance.adjust 权限 + 资金操作强制 2FA。
     * 平台超级管理员可对任意商户操作；商户侧自助入口见余额流水页的同名动作。
     */
    public static function adjustBalanceAction(): Action
    {
        return Action::make('adjustBalance')
            ->label(__('admin.finance.adjust.action'))
            ->icon('heroicon-o-scale')
            ->color('warning')
            ->visible(fn () => auth()->user()->can(Permissions::BALANCE_ADJUST))
            ->modalHeading(__('admin.finance.adjust.action'))
            ->modalDescription(fn (Merchant $record) => __('admin.finance.adjust.current_balance', ['amount' => number_format((float) $record->balance, 2)]))
            ->schema([
                TextInput::make('amount')
                    ->label(__('admin.finance.adjust.amount'))
                    ->helperText(__('admin.finance.adjust.amount_help'))
                    ->numeric()
                    ->required()
                    ->prefix('$'),
                Textarea::make('reason')
                    ->label(__('admin.finance.adjust.reason'))
                    ->required()
                    ->rows(2)
                    ->maxLength(500),
                FinanceSecurity::codeField(),
            ])
            ->action(function (Merchant $record, array $data) {
                try {
                    $user = auth()->user();
                    FinanceSecurity::assertVerified($user, $data['mfa_code'] ?? null);
                    app(BalanceService::class)->manualAdjust($record, $data['amount'], $user, $data['reason']);
                } catch (BalanceOperationException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('admin.finance.adjust.success'))->success()->send();
            });
    }

    /**
     * 平台侧代商户发起提现（"取款"）。商户自己的入口在提现管理列表页的头部动作
     * （ListMerchantWithdrawals::requestWithdrawalAction()），那个动作绑定登录态的
     * merchant_id，平台账号没有单一商户上下文所以看不到——这里补上按行选商户的版本。
     *
     * 只有平台侧账号（超级管理员 / 商户级管理员）可见，且需要 withdrawals.request
     * 权限 + 资金操作强制 2FA。可操作范围天然受限于 getEloquentQuery()——商户级
     * 管理员的列表只有自己名下的商户；action() 里再按 manageableMerchantIds()
     * 兜一层，防的是有人手工构造 Livewire 请求指定别家商户的记录 ID。
     *
     * 语义与商户自助申请完全一致：提交即将可提现余额转入待出款余额，落一条 pending 提现单，
     * 仍需在「提现管理」里审核放款（approveWithdrawal）才真正扣款——这里不做
     * "发起即放款"的捷径，放款是另一个人的另一次 2FA。
     */
    public static function requestWithdrawalAction(): Action
    {
        return Action::make('requestWithdrawal')
            ->label(__('admin.finance.withdrawal.request_for_merchant'))
            ->icon('heroicon-o-arrow-up-tray')
            ->color('info')
            ->visible(fn () => (bool) auth()->user()?->isPlatformStaff()
                && auth()->user()->can(Permissions::WITHDRAWALS_REQUEST))
            ->modalHeading(__('admin.finance.withdrawal.request_for_merchant'))
            ->modalDescription(fn (Merchant $record) => __('settlement.withdrawal.request_for_merchant_desc', [
                'merchant' => $record->name,
                'amount' => number_format((float) $record->availableBalance(), 2),
            ]))
            ->schema([
                TextInput::make('amount')
                    ->label(__('admin.finance.withdrawal.amount'))
                    ->numeric()
                    ->required()
                    ->minValue(0.01)
                    // 上限只是前端提示，真正的可提现余额校验在 BalanceService
                    // 的行锁事务里做（弹窗打开到提交之间余额可能已经变了）。
                    ->maxValue(fn (Merchant $record) => (float) $record->availableBalance())
                    ->prefix('$'),
                TextInput::make('payout_account')
                    ->label(__('admin.finance.withdrawal.payout_account'))
                    ->maxLength(255),
                Textarea::make('remark')
                    ->label(__('admin.finance.withdrawal.remark'))
                    ->rows(2)
                    ->maxLength(500),
                FinanceSecurity::codeField(),
            ])
            ->action(function (Merchant $record, array $data) {
                try {
                    $user = auth()->user();

                    $manageableIds = $user->manageableMerchantIds();

                    if ($manageableIds !== null && ! in_array($record->id, $manageableIds, true)) {
                        throw new BalanceOperationException(__('admin.finance.withdrawal.merchant_forbidden'));
                    }

                    FinanceSecurity::assertVerified($user, $data['mfa_code'] ?? null);

                    app(BalanceService::class)->requestWithdrawal(
                        $record,
                        $data['amount'],
                        $user,
                        $data['payout_account'] ?? null,
                        $data['remark'] ?? null,
                    );
                } catch (BalanceOperationException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('settlement.withdrawal.requested'))->success()->send();
            });
    }

    public static function getRelations(): array
    {
        return [
            PaymentSettingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListMerchants::route('/'),
            'create' => Pages\CreateMerchant::route('/create'),
            'edit' => Pages\EditMerchant::route('/{record}/edit'),
        ];
    }

    /**
     * 商户级管理员只能看到/管理自己 owner_id 名下的商户，超管不受限制。
     * 普通商户用户没有 merchants.manage 权限，getEloquentQuery() 走不到这里
     * （canViewAny() 已经把整个 Resource 挡掉）。
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->withSum('legacyPendingWithdrawals as legacy_pending_withdrawal_balance', 'amount');

        if (! auth()->user()?->is_super_admin) {
            $query->where('owner_id', auth()->id());
        }

        return $query;
    }

    /**
     * 超级管理员和商户级管理员都能访问这个 Resource（普通商户用户看不到
     * "商户管理"这个菜单）；商户级管理员看到的行已经被 getEloquentQuery() 限定。
     */
    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can(Permissions::MERCHANTS_MANAGE);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    /**
     * 显式声明，不依赖 Filament 在"没有注册 Policy"时的默认行为——
     * 这套系统里所有 Model 都没有配 Laravel Policy 类，全靠 Resource 里
     * 显式的 canX() 方法 + Gate::before 的超管短路来控制权限，
     * 漏写任何一个都可能导致按钮该出现的没出现、或者不该出现的出现了。
     */
    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    /**
     * 每次编辑授权都核对数据库中的当前归属，防止商户转移后旧页面继续写入。
     */
    public static function canEdit($record): bool
    {
        $actor = auth()->user();

        return $record instanceof Merchant && $actor instanceof User && $actor->status
            && static::canViewAny()
            && MerchantPaymentSettingsService::canManage($actor, $record);
    }

    /**
     * 删除商户是破坏性操作（关联订单/用户级联影响大），保持超级管理员专属，
     * 不下放给商户级管理员——即便是自己名下的商户也不能自己删。
     */
    public static function canDelete($record): bool
    {
        return (bool) auth()->user()?->is_super_admin;
    }
}
