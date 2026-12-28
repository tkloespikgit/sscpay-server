<?php

namespace App\Filament\Resources;

use App\Filament\Resources\OrderResource\Pages;
use App\Filament\Support\CryptoOrderDisplay;
use App\Filament\Support\HasOrderStatusBadgeLink;
use App\Models\Application;
use App\Models\CombinedOrder;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderShipping;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\CryptoAddressCheckService;
use App\Services\LogisticsTracking\LogisticsTrackingSyncService;
use App\Services\OrderPaymentStatusService;
use App\Services\OrderShippingService;
use App\Services\PaymentGateway\Exceptions\PaymentGatewayException;
use App\Support\CryptoFinanceAccess;
use App\Support\OrderStatusColor;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Livewire\Component;

/**
 * 订单管理（4.4 / 7.7 节）。列表支持商户、应用、支付方式、状态、
 * 客户邮箱、发货状态、平台、创建时间等筛选（常驻展示在表格上方）；
 * 详情页（ViewOrder）承担了"商品明细 + 物流信息 + 事件时间线 + 通知记录"
 * 的完整展示，见该 Page 类。手工建单走独立的 CreateManualOrder 页面
 * （不是标准的 Resource::create()，因为表单结构和下单流程都不一样）。
 */
class OrderResource extends Resource
{
    use HasOrderStatusBadgeLink;

    private const NAVIGATION_BADGE_STATUS = Order::STATUS_CRYPTO_REVIEW;

    private const NAVIGATION_BADGE_TOOLTIP = 'admin.order.crypto_review_badge';

    private const CREDITED_REVIEW_FILTER = 'crypto_credited_review';

    private const WITHDRAWAL_BLOCKERS_FILTER = 'pending_reversal_settlement';

    protected static ?string $model = Order::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = 9;

    protected static string|\UnitEnum|null $navigationGroup = null;

    public static function getNavigationGroup(): ?string
    {
        return __('admin.nav.order_management');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.order.nav_label');
    }

    public static function getNavigationBadge(): ?string
    {
        if (static::class !== self::class || ! static::canViewAny()) {
            return null;
        }

        $count = static::getEloquentQuery()->where('orders.status', self::NAVIGATION_BADGE_STATUS)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return static::class === self::class ? OrderStatusColor::get(self::NAVIGATION_BADGE_STATUS) : null;
    }

    public static function getModelLabel(): string
    {
        return __('admin.order.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.order.model_label_plural');
    }

    /** @return list<TextColumn> */
    public static function merchantColumns(bool $merchantForSuperAdminOnly = false): array
    {
        return [
            TextColumn::make('merchant.owner.name')
                ->label(__('admin.order.filters.agent'))
                ->visible(fn (): bool => (bool) auth()->user()?->is_super_admin)
                ->placeholder(__('admin.merchant.placeholders.owner_platform')),
            TextColumn::make('merchant.name')
                ->label(__('admin.order.columns.merchant_name'))
                ->visible(fn (): bool => $merchantForSuperAdminOnly
                    ? (bool) auth()->user()?->is_super_admin
                    : (bool) auth()->user()?->isPlatformStaff())
                ->searchable(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            // shipping.tracking_number 列会自动触发 shipping 的预加载，这里额外带上
            // shipping.operator，避免点击"物流信息"弹窗时才现查触发懒加载；
            // paymentMethod 用于把 payment_method 列从 method_code 换成 method_name 展示。
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'shipping.operator', 'paymentMethod', 'activeDisputeEvent', 'latestCryptoAddressCheck', ...CryptoOrderDisplay::RELATIONS,
                'cryptoRequests' => fn (HasMany $quotes): HasMany => $quotes->withExists(['chainEvents as verification_overdue' => self::overdueCryptoTransfers(...)]),
            ]))
            ->columns([
                ...static::merchantColumns(),
                // 只展示应用名称（不带 app_id），但全局搜索依然同时命中 app_id，
                // 方便直接粘贴 app_id 查订单。
                //
                // searchable() 里必须写「相对于关联模型的裸字段名」，不能写
                // applications.app_id 这种带表名的形式：关联列的搜索最终走
                // whereRelation('application', <字段>, 'like', ...)，Filament 会把
                // 带点的字段名当成 JSON 路径处理（applications.app_id ->
                // json_extract(`applications`, '$."app_id"')），MySQL 上直接报
                // Unknown column 'applications'。
                TextColumn::make('application.name')->label(__('admin.order.columns.application'))
                    ->placeholder(__('admin.order.placeholders.none'))
                    ->searchable(['app_id', 'name'])
                    ->toggleable(),

                ViewColumn::make('order_no')
                    ->label(__('admin.order.columns.order_no'))
                    ->searchable()
                    ->disabledClick()
                    ->view('filament.tables.order-references'),
                TextColumn::make('merchant_order_no')->label(__('admin.order.columns.merchant_order_no'))->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('combinedOrder.merchant_order_no')->label(__('combined.admin.title'))
                    ->searchable()->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn (): bool => auth()->user() instanceof User),
                TextColumn::make('transaction_id')->label(__('admin.order.columns.transaction_id'))
                    ->searchable()
                    ->copyable()
                    ->placeholder(__('admin.order.placeholders.none'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('customer_email')->label(__('admin.order.columns.customer_email'))
                    ->color('primary')
                    ->action(static::viewCustomerInfoAction()),

                TextColumn::make('status')->label(__('admin.order.columns.status'))
                    ->badge()
                    ->description(fn (Order $record): ?string => $record->payment_type === 'crypto' && $record->status === Order::STATUS_CRYPTO_VERIFYING
                        && $record->cryptoRequests->contains('verification_overdue', true) ? __('crypto.order.verification_overdue') : null)
                    ->formatStateUsing(fn (string $state): string => __('admin.order.statuses.'.$state))
                    ->color(fn (string $state): string => OrderStatusColor::get($state)),

                // 原币种实际应付居中；有折扣前差额时右下角小号删除线展示 original_amount。
                // 用内联 style，避免依赖 Filament 主题未收录的 Tailwind utility。
                TextColumn::make('amount')->label(__('admin.order.columns.amount_original'))
                    ->formatStateUsing(fn ($state, Order $record): string|HtmlString => static::originalCurrencyAmountState($record, $state))
                    ->html()
                    ->alignCenter()
                    ->sortable(),
                TextColumn::make('settlement_amount')->label(__('admin.order.columns.net_credit'))
                    ->state(fn (Order $record): ?string => $record->payment_type === 'crypto'
                        ? (CryptoOrderDisplay::totals($record) === null ? null : CryptoOrderDisplay::amount($record))
                        : ($record->settlement_amount === null ? null : number_format((float) $record->settlement_amount, 2).' USD'))
                    ->placeholder(__('admin.order.placeholders.none'))
                    ->tooltip(__('admin.order.columns.net_credit_sort_hint'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query
                        ->orderByRaw("CASE WHEN orders.payment_type = 'crypto' THEN 1 ELSE 0 END")
                        ->orderByRaw("CASE WHEN orders.payment_type = 'fiat' THEN orders.settlement_amount END ".($direction === 'desc' ? 'desc' : 'asc'))),
                // 商户优先展示对外名称，平台账号保留原名称；无关联时回退订单中的渠道代码。
                TextColumn::make('paymentMethod.method_name')->label(__('admin.order.columns.payment_method'))
                    ->state(fn (Order $record): ?string => static::paymentMethodLabel($record)),
                TextColumn::make('receipt_currency')->label(__('crypto.order.denomination'))
                    ->state(fn (Order $record): string => $record->payment_type === 'crypto' ? CryptoOrderDisplay::denomination($record) : 'USD')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('crypto_rate')->label(__('crypto.order.rate'))
                    ->state(fn (Order $record): string => $record->payment_type === 'crypto' ? CryptoOrderDisplay::rate($record) : '1 '.$record->currency.' = '.$record->exchange_rate.' USD')
                    ->visible(fn (): bool => (bool) auth()->user()?->isPlatformStaff())->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('crypto_fee')->label(__('crypto.order.fee'))
                    ->state(fn (Order $record): ?string => $record->payment_type === 'crypto' ? CryptoOrderDisplay::amount($record, 'fee') : null)
                    ->visible(fn (): bool => CryptoFinanceAccess::allowed(CryptoFinanceAccess::user(), Permissions::CRYPTO_FINANCE_VIEW))
                    ->toggleable(isToggledHiddenByDefault: true),
                static::shippingInfoColumn()->label(__('admin.order.fields.tracking_number'))
                    ->toggleable(isToggledHiddenByDefault: true),

                // 供应商轨迹最新状态（与上方 WP sync 列独立）；展示形态对齐「状态」列 badge。
                // 异常红 / 有轨迹绿 / 无轨迹灰；点击独立弹窗查看 tracking_* / 异常。
                TextColumn::make('shipping.tracking_status')->label(__('admin.order.columns.tracking_trail'))
                    ->badge()
                    ->placeholder(__('admin.order.placeholders.no_tracking_status'))
                    ->formatStateUsing(fn (?string $state): ?string => static::formatTrackingStatus($state))
                    ->tooltip(fn ($record) => static::trackingStatusTooltip($record->shipping))
                    ->color(fn ($record) => static::trackingStatusColumnColor($record))
                    ->action(static::viewTrackingTrailAction())
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('platform')->label(__('admin.order.columns.platform'))->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latestCryptoAddressCheck.status')->label(__('crypto.address_check.status'))
                    ->formatStateUsing(fn (string $state): string => __('crypto.address_check.states.'.$state))->badge()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('latestCryptoAddressCheck.completed_at')->label(__('crypto.address_check.completed_at'))
                    ->dateTime()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')->label(__('admin.order.columns.created_at'))->dateTime()->sortable(),
            ])
            // 筛选项按「订单信息 → 归属维度 → 状态维度 → 时间范围」排列，
            // 代理和商户放在最后，只给超级管理员和商户管理员。
            ->filters([
                Filter::make('order_no')
                    ->label(__('admin.order.filters.order_no'))
                    ->schema([
                        TextInput::make('order_no')
                            ->label(__('admin.order.filters.order_no'))
                            ->placeholder(__('admin.order.filters.order_no_placeholder')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        trim((string) ($data['order_no'] ?? '')) !== '',
                        fn (Builder $q): Builder => $q->where('order_no', 'like', '%'.trim((string) $data['order_no']).'%')
                    )),

                Filter::make('merchant_order_no')
                    ->label(__('admin.order.filters.merchant_order_no'))
                    ->schema([
                        TextInput::make('merchant_order_no')
                            ->label(__('admin.order.filters.merchant_order_no'))
                            ->placeholder(__('admin.order.filters.merchant_order_no_placeholder')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        trim((string) ($data['merchant_order_no'] ?? '')) !== '',
                        fn (Builder $q): Builder => $q->where('merchant_order_no', 'like', '%'.trim((string) $data['merchant_order_no']).'%')
                    )),

                Filter::make('combined_payment')
                    ->label(__('combined.admin.order_no'))
                    ->visible(fn (): bool => (bool) auth()->user()?->can(Permissions::COMBINED_ORDERS_VIEW))
                    ->columnSpan(['default' => 'hidden'])
                    ->schema([
                        Hidden::make('combined_order_id'),
                        Hidden::make('child_order_no'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['combined_order_id'] ?? null, fn (Builder $q, $id): Builder => $q->where('orders.combined_order_id', $id))
                        ->when(filled($data['child_order_no'] ?? null), fn (Builder $q): Builder => $q->where('orders.order_no', trim($data['child_order_no']))))
                    ->indicateUsing(function (array $data): ?string {
                        $parentId = $data['combined_order_id'] ?? null;
                        $childOrderNo = $data['child_order_no'] ?? null;
                        $indicators = [];

                        if (filled($parentId)) {
                            $parentOrderNo = CombinedOrder::query()->whereKey($parentId)->value('order_no');
                            $indicators[] = __('combined.admin.order_no').': '.($parentOrderNo ?? $parentId);
                        }

                        if (filled($childOrderNo)) {
                            $indicators[] = __('combined.admin.child_order_no').': '.$childOrderNo;
                        }

                        return $indicators === [] ? null : implode(' · ', $indicators);
                    }),

                Filter::make('amount')
                    ->label(__('admin.order.columns.amount_original'))
                    ->schema([
                        TextInput::make('amount')
                            ->label(__('admin.order.columns.amount_original'))
                            ->inputMode('decimal')
                            ->placeholder('100.00'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $amount = trim((string) ($data['amount'] ?? ''));

                        if ($amount === '') {
                            return $query;
                        }

                        if (! is_numeric($amount)) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->where('amount', $amount);
                    }),

                Filter::make('transaction_id')
                    ->label(__('admin.order.filters.transaction_id'))
                    ->schema([
                        TextInput::make('transaction_id')
                            ->label(__('admin.order.filters.transaction_id'))
                            ->placeholder(__('admin.order.filters.transaction_id_placeholder')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        trim((string) ($data['transaction_id'] ?? '')) !== '',
                        fn (Builder $q): Builder => $q->where('transaction_id', 'like', '%'.trim((string) $data['transaction_id']).'%')
                    )),

                Filter::make('customer_email')
                    ->label(__('admin.order.filters.customer_email'))
                    ->schema([
                        TextInput::make('customer_email')
                            ->label(__('admin.order.filters.customer_email'))
                            ->placeholder(__('admin.order.filters.customer_email_placeholder')),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['customer_email'] ?? null,
                        fn ($q, $email) => $q->where('customer_email', 'like', '%'.$email.'%')
                    )),

                // Application 自带 MerchantScope，商户用户只会看到自己名下的应用；
                // 超级管理员可看到全平台应用。选项展示为 "app_id - 名称"。
                static::applicationFilter(),

                // 多选：同一笔查询里可以查看多条支付通道。
                SelectFilter::make('payment_method')
                    ->label(__('admin.order.filters.payment_method'))
                    ->multiple()
                    ->options(function () {
                        $user = auth()->user();

                        // 不加 withoutGlobalScopes()，交给 MerchantScope 自动隔离：
                        // 商户用户只会看到自己商户的支付方式，不会出现其他商户的配置。
                        if (! $user?->isPlatformStaff()) {
                            return PaymentMethod::query()->withTrashed()
                                ->orderBy('sort_order')
                                ->get(['method_code', 'method_name', 'display_name'])
                                ->mapWithKeys(fn (PaymentMethod $method): array => [$method->method_code => $method->merchantDisplayName()]);
                        }

                        // 平台侧账号（超管、商户级管理员）看到的是（自己可管理范围内）全部支付方式，
                        // 按商户分组展示，便于区分不同商户配置的同名/同 code 支付方式
                        // （按 code 筛选时会同时命中这些商户的订单）。MerchantScope 已经把
                        // 商户级管理员限制在自己名下的商户，这里不用再额外过滤。
                        return PaymentMethod::query()->withTrashed()
                            ->with('merchant')
                            ->orderBy('sort_order')
                            ->get()
                            ->groupBy(fn (PaymentMethod $method) => $method->merchant?->name ?? __('admin.payment_method.columns.system_level'))
                            ->map(fn ($methods) => $methods->pluck('method_name', 'method_code'))
                            ->toArray();
                    }),

                // 选项来自系统配置 order.platforms（见 Order::supportedPlatforms()）
                SelectFilter::make('platform')
                    ->label(__('admin.order.filters.platform'))
                    ->options(fn () => array_combine($platforms = Order::supportedPlatforms(), $platforms)),

                // 多选：如"争议中 + 争议审核中 + 已拒付"这类需要一起盯的状态组合。
                static::statusFilter(includeCrypto: true),

                SelectFilter::make(self::WITHDRAWAL_BLOCKERS_FILTER)
                    ->label(__('admin.order.filters.reversal_accounting_status'))
                    ->options(['pending' => __('admin.order.filters.settlement_pending')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        ($data['value'] ?? null) === 'pending',
                        fn (Builder $orders): Builder => $orders->blockingWithdrawals(),
                    )),

                // 发货状态：以是否存在物流记录（order_shippings）为准，
                // 不按订单 status 字段判断（订单可能已完成但补录物流等）。
                SelectFilter::make('shipping_status')
                    ->label(__('admin.order.filters.shipping_status'))
                    ->multiple()
                    ->options([
                        'shipped' => __('admin.order.filters.shipping_shipped'),
                        'unshipped' => __('admin.order.filters.shipping_unshipped'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $statuses = $data['values'] ?? [];
                        $shipped = in_array('shipped', $statuses, true);
                        $unshipped = in_array('unshipped', $statuses, true);

                        if ($shipped === $unshipped) {
                            return $query;
                        }

                        return $shipped ? $query->has('shipping') : $query->doesntHave('shipping');
                    }),

                // 创建时间拆成“开始时间 / 结束时间”两个独立筛选框，
                // 各自占一格，避免两个日期控件堆叠在同一个单元格里造成换行。
                Filter::make('created_from')
                    ->label(__('admin.order.filters.created_from'))
                    ->schema([
                        DateTimePicker::make('created_from')
                            ->label(__('admin.order.filters.created_from'))
                            ->native(false)
                            ->seconds()
                            ->displayFormat('Y-m-d H:i:s')
                            ->timezone(config('app.timezone'))
                            ->defaultFocusedDate(fn () => now()->startOfDay()),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['created_from'] ?? null,
                        fn ($q, $date) => $q->where('created_at', '>=', $date)
                    )),

                Filter::make('created_to')
                    ->label(__('admin.order.filters.created_to'))
                    ->schema([
                        DateTimePicker::make('created_to')
                            ->label(__('admin.order.filters.created_to'))
                            ->native(false)
                            ->seconds()
                            ->displayFormat('Y-m-d H:i:s')
                            ->timezone(config('app.timezone'))
                            ->defaultFocusedDate(fn () => now()->endOfDay())
                            // 控件清空会将时分秒归零，重选结束日期时需恢复日末默认值。
                            ->extraAlpineAttributes([
                                'x-init' => <<<'JS'
                                    const selectWithTime = selectDate.bind($data)
                                    selectDate = (day = null) => {
                                        if (! state) {
                                            const date = getDefaultFocusedDate()
                                            hour = date.hour()
                                            minute = date.minute()
                                            second = date.second()
                                        }
                                        selectWithTime(day)
                                    }
                                    JS,
                            ]),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['created_to'] ?? null,
                        fn ($q, $date) => $q->where('created_at', '<=', $date)
                    )),

                // 代理是商户的 owner。选项按当前账号能管理的商户收窄；
                // 「平台直管」对应 owner_id 为空的商户。
                static::agentFilter(),

                // Merchant 不挂 MerchantScope，选项要按账号收窄，避免列出管不到的商户。
                static::merchantFilter(),
            ])
            ->recordActions([
                ViewAction::make(),
                static::queryStatusAction(useListedRecord: true),
                static::queryCryptoAddressAction(useListedRecord: true),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * "查询最新状态"（文档第七节 /order-query）：列表行内和详情页头部共用同一个
     * Action 定义，避免两处各写一遍、改文案的时候漏改一处。用 ORDERS_VIEW 权限
     * 把关；查询结果可能补偿本地状态和记账，因此执行时仍须核对当前权限及租户范围。
     */
    public static function queryStatusAction(bool $useListedRecord = false): Action
    {
        $hasGateway = static fn (Order $record): bool => $record->payment_type !== 'crypto' && ! $record->isCombinedReceipt();

        return Action::make('queryOrderStatus')
            ->label(__('admin.order.actions.sync_payment_status'))
            ->icon('heroicon-o-arrow-path')
            ->authorize(fn (Order $record): bool => $hasGateway($record) && static::canDisplayQueryAction($record, $useListedRecord))
            ->visible(fn (Order $record): bool => static::canViewAny() && $hasGateway($record))
            ->action(function (Order $record, Component $livewire) use ($hasGateway): void {
                abort_unless($hasGateway($record) && static::canPerformOrderAction($record, Permissions::ORDERS_VIEW), 403);

                try {
                    $result = app(OrderPaymentStatusService::class)->queryAndApply($record);
                } catch (PaymentGatewayException $e) {
                    Notification::make()
                        ->title($e->isOrderNotFound()
                            ? __('admin.order.actions.query_status_not_found')
                            : __('admin.order.actions.query_status_failed', ['error' => $e->getMessage()]))
                        ->danger()
                        ->send();

                    return;
                } catch (\RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                if ($result['mapped_status'] === null) {
                    Notification::make()
                        ->title(__('admin.order.actions.query_status_unknown', ['status' => $result['queried_status']]))
                        ->warning()
                        ->send();

                    return;
                }

                if ($record->combined_order_id !== null) {
                    $livewire->dispatch('refresh-sidebar');
                }

                if ($result['changed']) {
                    Notification::make()
                        ->title(__('admin.order.actions.query_status_changed', [
                            'old' => __('admin.order.statuses.'.$result['old_status']),
                            'new' => __('admin.order.statuses.'.$result['new_status']),
                        ]))
                        ->success()
                        ->send();
                } else {
                    Notification::make()
                        ->title(__('admin.order.actions.query_status_unchanged', [
                            'status' => __('admin.order.statuses.'.$result['new_status']),
                        ]))
                        ->success()
                        ->send();
                }
            });
    }

    public static function queryCryptoAddressAction(bool $useListedRecord = false): Action
    {
        return Action::make('queryCryptoAddress')
            ->label(__($useListedRecord ? 'crypto.address_check.query_chain' : 'crypto.address_check.action'))
            ->icon('heroicon-o-magnifying-glass')
            ->authorize(fn (Order $record): bool => $record->payment_type === 'crypto' && static::canDisplayQueryAction($record, $useListedRecord))
            ->action(function (Order $record): void {
                abort_unless($record->payment_type === 'crypto' && static::canPerformOrderAction($record, Permissions::ORDERS_VIEW), 403);
                try {
                    $check = app(CryptoAddressCheckService::class)->requestManual(auth()->user(), $record);
                    $notification = Notification::make()->title(__('crypto.address_check.states.'.$check->status));
                    if ($check->status === 'error') {
                        $notification->body(__('crypto.address_check.failed'))->danger();
                    } else {
                        $notification->body(__($check->status === 'completed' ? 'crypto.address_check.recent' : 'crypto.address_check.queued'))->success();
                    }
                    $notification->send();
                } catch (\DomainException $exception) {
                    Notification::make()->title(__('crypto.address_check.failed'))->danger()->send();
                }
            });
    }

    private static function canDisplayQueryAction(Order $record, bool $useListedRecord): bool
    {
        if (! $useListedRecord) {
            return static::canPerformOrderAction($record, Permissions::ORDERS_VIEW);
        }

        $user = auth()->user();
        if (! $user instanceof User || ! $user->status || ! $user->can(Permissions::ORDERS_VIEW)) {
            return false;
        }

        $merchantIds = once(fn () => $user->manageableMerchantIds());

        return $merchantIds === null || in_array((int) $record->merchant_id, $merchantIds, true);
    }

    public static function canPerformOrderAction(Order $record, string $permission): bool
    {
        if ($record->isCombinedReceipt() && in_array($permission, [
            Permissions::ORDERS_REFUND, Permissions::ORDERS_CHARGEBACK, Permissions::ORDER_DISPUTES_OPEN,
        ], true)) {
            return false;
        }

        $user = auth()->user();
        if (! $user instanceof User) {
            return false;
        }

        $user->refresh();
        if (! $user->status || ! $user->can(Permissions::ORDERS_VIEW) || ! $user->can($permission)) {
            return false;
        }

        $merchantId = Order::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereKey($record->id)->value('merchant_id');
        $merchantIds = $user->manageableMerchantIds();

        return $merchantId !== null && ($merchantIds === null || in_array((int) $merchantId, $merchantIds, true));
    }

    public static function paymentMethodLabel(Order $record): ?string
    {
        if ($record->isCombinedReceipt()) {
            return __('combined.receipt.sources.'.str_replace('manual_', '', $record->payment_method));
        }

        return (auth()->user()?->isPlatformStaff()
            ? $record->paymentMethod?->method_name
            : $record->paymentMethod?->merchantDisplayName()) ?? $record->payment_method;
    }

    public static function checkoutCustomerIpEntry(): TextEntry
    {
        return TextEntry::make('checkout_customer_ip')
            ->label(__('admin.order.fields.checkout_customer_ip'))
            ->copyable()
            ->visible(fn (Order $record): bool => filled($record->checkout_customer_ip));
    }

    /**
     * 列表页"客户邮箱"列点击弹窗：展示当前订单快照里的客户信息（姓名、邮箱、
     * 手机号、收货地址）。订单表自己就冗余存了这些字段（下单时快照，不随
     * 用户后续修改资料而变），所以直接用只读 infolist 展示本记录即可，不需要
     * 额外查询客户表。
     */
    public static function viewCustomerInfoAction(): Action
    {
        return Action::make('viewCustomerInfo')
            ->label(__('admin.order.columns.customer_email'))
            ->modalHeading(__('admin.order.modals.customer_info_heading'))
            ->modalSubmitAction(false)
            ->modalCancelAction(fn (Action $action) => $action->label(__('admin.order.modals.close')))
            ->schema([
                Grid::make(2)->schema([
                    TextEntry::make('customer_first_name')->label(__('admin.order.fields.customer_first_name'))
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('customer_last_name')->label(__('admin.order.fields.customer_last_name'))
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('customer_email')->label(__('admin.order.fields.customer_email'))->copyable(),
                    TextEntry::make('customer_phone')->label(__('admin.order.fields.customer_phone'))
                        ->placeholder(__('admin.order.placeholders.none')),
                    static::checkoutCustomerIpEntry(),
                    TextEntry::make('shipping_address_line1')->label(__('admin.order.fields.address'))
                        ->placeholder(__('admin.order.placeholders.none'))
                        ->columnSpanFull(),
                    TextEntry::make('shipping_address_line2')->label(__('admin.order.fields.address_line2'))
                        ->placeholder(__('admin.order.placeholders.none'))
                        ->columnSpanFull(),
                    TextEntry::make('shipping_city')->label(__('admin.order.fields.city'))
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping_state')->label(__('admin.order.fields.state'))
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping_zip')->label(__('admin.order.fields.zip'))
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping_country')->label(__('admin.order.fields.country'))
                        ->placeholder(__('admin.order.placeholders.none')),
                ]),
            ]);
    }

    /** 发货状态与物流同步状态合并，平台、商户和观察者共用只读物流弹窗。 */
    public static function shippingInfoColumn(): TextColumn
    {
        return TextColumn::make('shipping.tracking_number')->label(__('admin.order.columns.shipping_status'))
            ->placeholder(__('admin.order.placeholders.not_shipped'))
            ->size(TextSize::ExtraSmall)
            ->limit(24)
            ->tooltip(fn (Order $record): ?string => $record->shipping?->tracking_number)
            ->color(fn (Order $record): string => match ($record->shipping?->sync_status) {
                OrderShipping::SYNC_STATUS_SYNCED => 'success',
                OrderShipping::SYNC_STATUS_FAILED => 'danger',
                default => 'gray',
            })
            ->action(static::viewShippingInfoAction());
    }

    /**
     * 列表「发货状态」列弹窗：仅录入信息 + WP sync。
     * 未发货无 shipping 时禁用。
     */
    public static function viewShippingInfoAction(): Action
    {
        return Action::make('viewShippingInfo')
            ->label(__('admin.order.columns.shipping_status'))
            ->modalHeading(__('admin.order.modals.shipping_info_heading'))
            ->modalWidth(Width::Medium)
            ->modalSubmitAction(false)
            ->modalCancelAction(fn (Action $action) => $action->label(__('admin.order.modals.close')))
            ->disabled(fn ($record) => ! $record->shipping)
            ->schema([
                TextEntry::make('shipping.logistics_company')->label(__('admin.order.fields.logistics_company'))
                    ->placeholder(__('admin.order.placeholders.none')),
                TextEntry::make('shipping.tracking_number')->label(__('admin.order.fields.tracking_number'))
                    ->copyable()
                    ->placeholder(__('admin.order.placeholders.none')),
                TextEntry::make('shipping.tracking_url')->label(__('admin.order.fields.tracking_url'))
                    ->url(fn ($record) => $record->shipping?->tracking_url)
                    ->openUrlInNewTab()
                    ->placeholder(__('admin.order.placeholders.none')),
                TextEntry::make('shipping.shipped_at')->label(__('admin.order.fields.shipped_at'))
                    ->dateTime()
                    ->placeholder(__('admin.order.placeholders.none')),
                TextEntry::make('shipping.sync_status')->label(__('admin.order.fields.sync_status'))
                    ->visible(fn (Order $record): bool => ! $record->isCombinedReceipt())
                    ->badge()
                    ->formatStateUsing(fn (?string $state) => $state ? __('admin.order.sync_statuses.'.$state) : null)
                    ->color(fn (?string $state) => match ($state) {
                        OrderShipping::SYNC_STATUS_SYNCED => 'success',
                        OrderShipping::SYNC_STATUS_FAILED => 'danger',
                        default => 'gray',
                    }),
                TextEntry::make('shipping.sync_message')->label(__('admin.order.fields.sync_message'))
                    ->visible(fn (Order $record): bool => ! $record->isCombinedReceipt())
                    ->placeholder(__('admin.order.placeholders.none'))
                    ->columnSpanFull(),
                TextEntry::make('shipping.operator.name')->label(__('admin.order.fields.operator'))
                    ->state(fn ($record) => $record->shipping?->operator_id === OrderShippingService::API_OPERATOR_ID
                        ? 'API'
                        : $record->shipping?->operator?->name)
                    ->placeholder(__('admin.order.placeholders.none')),
                TextEntry::make('shipping.remark')->label(__('admin.order.fields.remark'))
                    ->placeholder(__('admin.order.placeholders.none'))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * 列表「物流轨迹」列独立弹窗：供应商 tracking_* 与异常字段（不含 WP sync）。
     */
    public static function viewTrackingTrailAction(): Action
    {
        return Action::make('viewTrackingTrail')
            ->label(__('admin.order.columns.tracking_trail'))
            ->modalHeading(__('admin.order.modals.tracking_trail_heading'))
            ->modalWidth(Width::Medium)
            ->modalSubmitAction(false)
            ->modalCancelAction(fn (Action $action) => $action->label(__('admin.order.modals.close')))
            ->disabled(fn ($record) => ! $record->shipping)
            ->schema([
                Grid::make(2)->schema([
                    TextEntry::make('shipping.tracking_provider')->label(__('admin.order.fields.tracking_provider'))
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping.tracking_number')->label(__('admin.order.fields.tracking_number'))
                        ->copyable()
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping.tracking_status')->label(__('admin.order.fields.tracking_status'))
                        ->formatStateUsing(fn (?string $state): ?string => static::formatTrackingStatus($state))
                        ->placeholder(__('admin.order.placeholders.no_tracking_status')),
                    TextEntry::make('shipping.tracking_sub_status')->label(__('admin.order.fields.tracking_sub_status'))
                        ->formatStateUsing(fn (?string $state): ?string => static::formatTrackingSubStatus($state))
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping.tracking_last_event_at')->label(__('admin.order.fields.tracking_last_event_at'))
                        ->dateTime()
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping.tracking_delivered_at')->label(__('admin.order.fields.tracking_delivered_at'))
                        ->dateTime()
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping.tracking_last_event_desc')->label(__('admin.order.fields.tracking_last_event_desc'))
                        ->placeholder(__('admin.order.placeholders.none'))
                        ->columnSpanFull(),
                    TextEntry::make('shipping.logistics_anomaly')->label(__('admin.order.fields.logistics_anomaly'))
                        ->formatStateUsing(fn (?bool $state): ?string => match ($state) {
                            true => __('admin.order.filters.logistics_anomaly_yes'),
                            false => __('admin.order.filters.logistics_anomaly_no'),
                            default => null,
                        })
                        ->badge()
                        ->color(fn (?bool $state): string => $state ? 'danger' : 'success')
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping.logistics_anomaly_at')->label(__('admin.order.fields.logistics_anomaly_at'))
                        ->dateTime()
                        ->placeholder(__('admin.order.placeholders.none')),
                    TextEntry::make('shipping.logistics_anomaly_reason')->label(__('admin.order.fields.logistics_anomaly_reason'))
                        ->formatStateUsing(fn (?string $state): ?string => static::formatLogisticsAnomalyReason($state))
                        ->placeholder(__('admin.order.placeholders.none'))
                        ->columnSpanFull(),
                    TextEntry::make('shipping.tracking_error')->label(__('admin.order.fields.tracking_error'))
                        ->placeholder(__('admin.order.placeholders.none'))
                        ->columnSpanFull(),
                ]),
            ]);
    }

    /**
     * 列表「物流轨迹」列颜色：异常红 / 有供应商轨迹绿 / 否则灰（与 WP sync 无关）。
     */
    public static function trackingStatusColumnColor(Order $record): string
    {
        $shipping = $record->shipping;

        if (! $shipping) {
            return 'gray';
        }

        if ($shipping->logistics_anomaly) {
            return 'danger';
        }

        if (filled($shipping->tracking_status) || filled($shipping->tracking_last_event_desc)) {
            return 'success';
        }

        return 'gray';
    }

    public static function formatLogisticsAnomalyReason(?string $reason): ?string
    {
        if ($reason === null || $reason === '') {
            return null;
        }

        $key = 'admin.order.logistics_anomaly_reasons.'.$reason;
        $translated = __($key, ['days' => match ($reason) {
            LogisticsTrackingSyncService::ANOMALY_NO_DELIVERY => LogisticsTrackingSyncService::noDeliveryDays(),
            LogisticsTrackingSyncService::ANOMALY_STALE => LogisticsTrackingSyncService::staleDays(),
            default => '',
        }]);

        return $translated === $key ? $reason : $translated;
    }

    /**
     * 列表「成交额 USD」保留两位小数；观察者可传入折算。
     *
     * @param  (callable(string): string)|null  $scaleAmount
     */
    public static function convertedAmountState(
        Order $record,
        mixed $amountState,
        ?callable $scaleAmount = null,
    ): string {
        $raw = $scaleAmount !== null
            ? (string) $scaleAmount((string) ($amountState ?? '0'))
            : (string) ($amountState ?? '0');

        return '$'.number_format((float) $raw, 2, '.', ',');
    }

    /**
     * 列表「原始币种金额」单元格：主金额居中；有折扣前差额时右下角小号删除线展示 original_amount。
     * $scaleAmount 供观察者面板折算展示金额；平台/客服传 null。
     *
     * @param  (callable(string): string)|null  $scaleAmount
     */
    public static function originalCurrencyAmountState(
        Order $record,
        mixed $amountState,
        ?callable $scaleAmount = null,
    ): string|HtmlString {
        $displayAmount = $scaleAmount !== null
            ? (string) $scaleAmount((string) $amountState)
            : (string) $amountState;
        $main = number_format((float) $displayAmount, 2).' '.strtoupper((string) $record->currency);

        if (! $record->hasDistinctOriginalAmount()) {
            return $main;
        }

        $rawOriginal = (string) $record->original_amount;
        $originalValue = $scaleAmount !== null ? (string) $scaleAmount($rawOriginal) : $rawOriginal;
        $struck = number_format((float) $originalValue, 2).' '.strtoupper((string) $record->currency);

        return new HtmlString(
            '<div style="display:flex;flex-direction:column;align-items:center;gap:0.125rem;width:100%">'
            .'<span>'.e($main).'</span>'
            .'<span style="align-self:flex-end;font-size:0.75rem;line-height:1.2;color:var(--gray-500);text-decoration:line-through">'
            .e($struck)
            .'</span>'
            .'</div>'
        );
    }

    /**
     * 物流 Provider 主状态展示：有翻译用译文，未知枚举回退原文（库内仍存英文码）。
     */
    public static function formatTrackingStatus(?string $status): ?string
    {
        return static::translateTrackingEnum($status, 'admin.order.tracking_statuses.');
    }

    /**
     * 物流 Provider 子状态展示：有翻译用译文，未知枚举回退原文。
     */
    public static function formatTrackingSubStatus(?string $subStatus): ?string
    {
        return static::translateTrackingEnum($subStatus, 'admin.order.tracking_sub_statuses.');
    }

    /**
     * 列表轨迹列 tooltip：译文 + 原文枚举，便于对照 Provider 文档。
     */
    public static function trackingStatusTooltip(?OrderShipping $shipping): ?string
    {
        if ($shipping === null || blank($shipping->tracking_status)) {
            return null;
        }

        $raw = (string) $shipping->tracking_status;
        $label = static::formatTrackingStatus($raw) ?? $raw;
        $parts = [$label === $raw ? $raw : "{$label} ({$raw})"];

        if (filled($shipping->tracking_sub_status)) {
            $subRaw = (string) $shipping->tracking_sub_status;
            $subLabel = static::formatTrackingSubStatus($subRaw) ?? $subRaw;
            $parts[] = $subLabel === $subRaw ? $subRaw : "{$subLabel} ({$subRaw})";
        }

        return implode(' · ', $parts);
    }

    private static function translateTrackingEnum(?string $value, string $keyPrefix): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $key = $keyPrefix.$value;
        $translated = __($key);

        return $translated === $key ? $value : $translated;
    }

    /**
     * 列表页底部"本次查询统计"：按币种分组统计原始金额合计 / 折算 USD 合计 / 订单笔数，
     * 基于当前筛选 + 搜索后的完整结果集（不受分页影响，见 getFilteredSortedTableQuery()）。
     * 用 toBase() 退化成普通 query builder 再做 groupBy 聚合——避免用 Eloquent 语义
     * 对聚合行（缺 id 等字段）做模型 hydration / 关联预加载。
     *
     * 总额是"本次筛选命中了什么"，天然包含待支付/失败/已过期这些从没收到过钱的
     * 订单；另外单列一组"其中已支付"，口径与仪表盘的总成交额完全一致
     * （Order::scopePaidEver()），这样两个页面的数字可以直接对上。
     */
    public static function currencyStats($livewire): Collection
    {
        $query = $livewire->getFilteredSortedTableQuery();

        if (! $query) {
            return collect();
        }

        return $query->withoutCombinedReceipts()->toBase()
            // 清掉表格默认的 created_at 排序：GROUP BY 聚合查询里保留非聚合列的
            // ORDER BY，在 MySQL ONLY_FULL_GROUP_BY 模式下会直接报错。
            ->reorder()
            ->groupBy('currency')
            ->orderBy('currency')
            ->selectRaw(...static::currencyStatsSelect())
            ->get();
    }

    /**
     * 「本次查询统计」的聚合表达式 + 绑定。抽出来给观察者面板的同名统计共用——
     * 两边渲染的是同一个 Blade（order-currency-stats），字段必须完全一致，
     * 少一个就会在视图里取到 undefined property。
     *
     * @return array{0: string, 1: array<int, string>}
     */
    public static function currencyStatsSelect(): array
    {
        $neverPaid = Order::NEVER_PAID_STATUSES;
        $placeholders = implode(',', array_fill(0, count($neverPaid), '?'));
        $paidOnly = "CASE WHEN status NOT IN ({$placeholders}) THEN %s ELSE 0 END";

        return [
            'currency,'
            .' COUNT(*) as orders_count,'
            .' SUM(amount) as total_amount,'
            .' SUM(converted_amount) as total_converted_amount,'
            .' SUM('.sprintf($paidOnly, '1').') as paid_orders_count,'
            .' SUM('.sprintf($paidOnly, 'converted_amount').') as paid_converted_amount',
            [...$neverPaid, ...$neverPaid],
        ];
    }

    public static function applicationFilter(): SelectFilter
    {
        return SelectFilter::make('application_id')
            ->label(__('admin.order.filters.application'))
            ->multiple()
            ->options(fn () => Application::orderBy('name')->get(['id', 'app_id', 'name'])
                ->mapWithKeys(fn ($app) => [$app->id => $app->app_id.' - '.$app->name]))
            ->searchable();
    }

    private static function overdueCryptoTransfers(Builder $events): Builder
    {
        return $events->select('crypto_payment_request_id')->where('crypto_payment_requests.status', 'confirming')
            ->whereNotNull('verified_at')->whereNull('orphaned_at')
            ->groupBy('crypto_payment_request_id')->havingRaw('MAX(block_time) <= ?', [now()->subDay()]);
    }

    public static function statusFilter(bool $includeCrypto = false): SelectFilter
    {
        $filter = SelectFilter::make('status')->label(__('admin.order.filters.status'))->multiple()->options([
            'pending' => __('admin.order.statuses.pending'),
            ...($includeCrypto ? [
                Order::STATUS_CRYPTO_VERIFYING => __('admin.order.statuses.crypto_verifying'),
                Order::STATUS_CRYPTO_REVIEW => __('admin.order.statuses.crypto_review'),
                self::CREDITED_REVIEW_FILTER => __('crypto.order.credited_review'),
            ] : []),
            'paid' => __('admin.order.statuses.paid'),
            'pending_settlement' => __('admin.order.statuses.pending_settlement'),
            'shipped' => __('admin.order.statuses.shipped'),
            'completed' => __('admin.order.statuses.completed'),
            'cancelled' => __('admin.order.statuses.cancelled'),
            'failed' => __('admin.order.statuses.failed'),
            'expired' => __('admin.order.statuses.expired'),
            'disputing' => __('admin.order.statuses.disputing'),
            'dispute_review' => __('admin.order.statuses.dispute_review'),
            'partially_refunded' => __('admin.order.statuses.partially_refunded'),
            'refunded' => __('admin.order.statuses.refunded'),
            'chargeback' => __('admin.order.statuses.chargeback'),
        ]);

        if (! $includeCrypto) {
            return $filter;
        }

        return $filter->query(fn (Builder $query, array $data): Builder => self::filterByStatuses($query, $data['values'] ?? []));
    }

    /** @param list<string> $statuses */
    private static function filterByStatuses(Builder $query, array $statuses): Builder
    {
        if ($statuses === []) {
            return $query;
        }

        if (! in_array(self::CREDITED_REVIEW_FILTER, $statuses, true)) {
            return $query->whereIn('orders.status', $statuses);
        }

        return $query->where(function (Builder $matches) use ($statuses): void {
            $matches->whereIn('orders.status', array_diff($statuses, [self::CREDITED_REVIEW_FILTER]))
                ->orWhere(fn (Builder $paid): Builder => $paid
                    ->where('payment_type', 'crypto')
                    ->whereNotNull('paid_at')
                    ->whereHas('cryptoIncome')
                    ->whereHas('cryptoRequests', fn (Builder $requests): Builder => $requests
                        ->where(fn (Builder $reasons): Builder => $reasons->where('status', 'review')->orWhereNotNull('review_reason'))));
        });
    }

    public static function agentFilter(): SelectFilter
    {
        return SelectFilter::make('agent_id')
            ->label(__('admin.order.filters.agent'))
            ->multiple()
            ->visible(fn (): bool => (bool) auth()->user()?->isPlatformStaff())
            ->options(fn (): array => static::agentFilterOptions())
            ->searchable()
            ->query(function (Builder $query, array $data): Builder {
                $agents = $data['values'] ?? [];

                return $query->when($agents, fn (Builder $query): Builder => $query->whereHas(
                    'merchant',
                    fn (Builder $merchantQuery): Builder => $merchantQuery->where(
                        fn (Builder $owners): Builder => $owners
                            ->whereIn('owner_id', array_diff($agents, ['platform']))
                            ->when(in_array('platform', $agents, true), fn (Builder $owners): Builder => $owners->orWhereNull('owner_id')),
                    ),
                ));
            });
    }

    public static function getWithdrawalBlockersUrl(int $merchantId): ?string
    {
        $user = auth()->user();
        if (! $user instanceof User || ! static::canViewAny()) {
            return null;
        }

        $merchantIds = $user->manageableMerchantIds();
        if ($merchantIds !== null && ! in_array($merchantId, $merchantIds, true)) {
            return null;
        }

        $filters = [self::WITHDRAWAL_BLOCKERS_FILTER => ['value' => 'pending']];
        if ($user->isPlatformStaff()) {
            $filters['merchant_id'] = ['values' => [$merchantId]];
        }

        return static::getUrl('index', ['filters' => $filters]);
    }

    public static function merchantFilter(): SelectFilter
    {
        return SelectFilter::make('merchant_id')
            ->label(__('admin.order.filters.merchant'))
            ->multiple()
            ->visible(fn (): bool => (bool) auth()->user()?->isPlatformStaff())
            ->options(fn (): array => static::merchantFilterOptions())
            ->searchable();
    }

    /**
     * @return array<string, string>
     */
    private static function agentFilterOptions(): array
    {
        $merchants = static::filterableMerchants();
        $options = User::query()
            ->whereIn('id', (clone $merchants)->select('owner_id'))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        if ((clone $merchants)->whereNull('owner_id')->exists()) {
            $options = ['platform' => __('admin.merchant.placeholders.owner_platform')] + $options;
        }

        return $options;
    }

    /**
     * @return array<int|string, string>
     */
    private static function merchantFilterOptions(): array
    {
        return static::filterableMerchants()->orderBy('name')->pluck('name', 'id')->all();
    }

    private static function filterableMerchants(): Builder
    {
        $user = auth()->user();
        $merchants = Merchant::query();

        if (! $user instanceof User || ! $user->isPlatformStaff()) {
            return $merchants->whereKey([]);
        }

        if ($user->isMerchantManager()) {
            $merchants->where('owner_id', $user->id);
        }

        return $merchants;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrders::route('/'),
            'create-manual' => Pages\CreateManualOrder::route('/create-manual'),
            'view' => Pages\ViewOrder::route('/{record}'),
        ];
    }

    /**
     * 手工建单和 API 建单是唯一两条订单来源，后台不提供"直接新建订单"的
     * 标准 CRUD 入口（那样会绕开金额校验 / 汇率快照 / 风控）——这个方法
     * 控制的是 Filament 默认 CreateRecord 路由，我们的手工建单走独立的
     * create-manual 路由，权限判断见 CreateManualOrder 页面自己的
     * canAccess()（需要 orders.create_manual 权限）。
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * 订单是财务记录，不允许在后台编辑已生成的核心字段（金额、汇率快照等）
     * ——如果需要变更，应该走退款/取消这类业务操作而不是直接改字段。
     * 详情页仍然可以"录入物流"，因为那是独立的 OrderShipping 写入路径
     * （见 ViewOrder 里 recordShipment 动作的 orders.ship 权限判断）。
     */
    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canViewAny(): bool
    {
        return (bool) auth()->user()?->can(Permissions::ORDERS_VIEW);
    }

    public static function canView($record): bool
    {
        return static::canViewAny();
    }
}
