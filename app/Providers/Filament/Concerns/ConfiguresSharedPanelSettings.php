<?php

namespace App\Providers\Filament\Concerns;

use App\Filament\Auth\EditProfile;
use App\Filament\Auth\Login;
use App\Filament\Pages\AdminDashboard;
use App\Filament\Resources\OrderDisputeEventResource\Pages\ListOrderDisputeEvents;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Support\OrderTableToolbar;
use App\Http\Controllers\PluginDownloadController;
use App\Services\CryptoOrderStatisticsService;
use App\Support\CryptoFinanceAccess;
use App\Support\Permissions;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Table;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\FilamentInfoWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;

/**
 * 平台面板（AdminPanelProvider）和商户面板（MerchantPanelProvider）共用的配置：
 * 同一批 Resource/Page/Widget、同一个登录/资料页类、同一套中间件、同一段侧边栏样式、
 * 同一个订单列表统计 render hook、同一套 2FA 配置。两个 Provider 只在
 * id()/path()/domain()/default()/plugins() 这几处不同（各自的 panel() 方法里链式追加），
 * 抽到这里避免几十行配置重复一份、以后改一处忘改另一处。
 *
 * 共享同一批 Resource 类文件是安全的——每个 Resource 已经用 canViewAny()/
 * getEloquentQuery() 做了完整的角色级授权与行级隔离，商户账号即使能在商户面板里
 * "发现"到 AdminResource/SystemConfigResource 这些平台专属资源，canViewAny() 也会
 * 直接拒绝，不会泄露任何数据或菜单项。
 */
trait ConfiguresSharedPanelSettings
{
    protected function applySharedSettings(Panel $panel): Panel
    {
        // 全站时间显示统一格式；具体时区由下面的 FilamentTimezone::set() 按当前登录用户
        // 所属商户动态解析，二者共同作用于所有未显式指定格式/时区的 ->dateTime() 调用
        // （目前全项目所有调用都是这种不带参数的写法，无需逐处修改）。
        Table::configureUsing(fn (Table $table) => $table->defaultDateTimeDisplayFormat('Y/m/d H:i:s'));
        Schema::configureUsing(fn (Schema $schema) => $schema->defaultDateTimeDisplayFormat('Y/m/d H:i:s'));

        // 超级管理员/商户管理员没有单一所属商户，回退系统默认时区。
        FilamentTimezone::set(fn () => auth()->user()?->merchant?->timezone ?: config('app.timezone', 'UTC'));

        return $panel
            ->profile(EditProfile::class, isSimple: false)
            ->login(Login::class)
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                AdminDashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
                FilamentInfoWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authenticatedRoutes(function (): void {
                Route::get('/plugins/gateway/download', [PluginDownloadController::class, 'gateway'])
                    ->can(Permissions::PAYMENT_METHODS_MANAGE)
                    ->middleware('throttle:60,1')
                    ->name('plugins.gateway.download');
            })
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => view('filament.account-settings-link')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.components.responsive-content-width')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.components.dashboard-trend-charts')->render(),
                scopes: AdminDashboard::class,
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.resources.order-dispute-event.unread-navigation')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.components.order-status-navigation')->render(),
            )
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => '
                <style>
                /* 未选中时的菜单文字与图标颜色 */
.fi-sidebar-item-button {
    color: #4b5563 !important;
}

/* 鼠标悬浮在菜单上时的扁平背景（保持扁平化设计） */
.fi-sidebar-item-button:hover {
    background-color: rgba(0, 0, 0, 0.05) !important; /* 浅色模式悬浮 */
}
.dark .fi-sidebar-item-button:hover {
    background-color: rgba(255, 255, 255, 0.05) !important; /* 暗黑模式悬浮 */
}

/* 当前激活/选中菜单的背景色和文字颜色 */
.fi-sidebar-item-active .fi-sidebar-item-button {
    background-color: #e5e7eb !important; /* 选中后的扁平背景块 */
    color: #111827 !important;            /* 选中后的文字颜色 */
}
.dark .fi-sidebar-item-active .fi-sidebar-item-button {
    background-color: #374151 !important;
    color: #ffffff !important;
}
/* 浅色模式右侧主背景 */
body, .fi-main, .fi-layout {
    background-color: #f9fafb !important; /* 这里改成你想要的右侧背景色（例如极浅灰） */
}

/* 暗黑模式右侧主背景 */
.dark body, .dark .fi-main, .dark .fi-layout {
    background-color: #0b0f19 !important; /* 这里改成你想要的暗黑主背景色 */
}
/* 订单详情「下单时请求发送邮件」的勾选图标默认撑满格子，重发按钮会被挤出去 */
.order-send-mail-entry .fi-in-entry-content {
    width: auto;
    flex: none;
}
.order-send-mail-entry .fi-in-entry-content-ctn {
    flex-wrap: wrap;
}
.order-fulfillment-heading {
    font-weight: 700;
    font-size: 1rem;
    line-height: 1.4;
}
.order-fulfillment-rule {
    border: 0;
    border-top: 1px dashed #d1d5db;
    margin: 0.9rem 0;
}
.dark .order-fulfillment-rule {
    border-top-color: #4b5563;
}
.order-fulfillment-link {
    color: #2563eb;
    font-weight: 600;
    text-decoration: underline;
}
.dark .order-fulfillment-link {
    color: #93c5fd;
}
.fi-input-wrp.payment-method-domain-binding .fi-input-wrp-suffix {
    align-items: stretch;
    padding-inline: 0;
    border-inline-start: 0;
}
.payment-method-domain-binding .fi-input-wrp-actions {
    display: grid;
    align-items: stretch;
    flex: 1;
}
.payment-method-domain-binding .fi-btn {
    border-start-start-radius: 0;
    border-end-start-radius: 0;
    white-space: nowrap;
}
                </style>
                '
            )
            ->renderHook(TablesRenderHook::HEADER_CELL, function (array $data): string {
                $livewire = Livewire::current();

                if ($data['isReordering'] || ! $livewire || ! method_exists($livewire, 'renderOrderHeaderFilter')) {
                    return '';
                }

                return $livewire->renderOrderHeaderFilter($data['column']);
            })
            ->renderHook(
                TablesRenderHook::TOOLBAR_REORDER_TRIGGER_BEFORE,
                function (): string {
                    $livewire = Livewire::current();

                    if ($livewire instanceof ListOrderDisputeEvents) {
                        return view('filament.resources.order-dispute-event.unread-filter', [
                            'checked' => (bool) ($livewire->tableFilters['unread_replies']['isActive'] ?? false),
                        ])->render();
                    }

                    if (! $livewire instanceof ListOrders) {
                        return '';
                    }

                    return view('filament.tables.order-list-summary-trigger', ['expanded' => $livewire->showOrderSummary])->render();
                }
            )
            ->renderHook(
                TablesRenderHook::TOOLBAR_COLUMN_MANAGER_TRIGGER_BEFORE,
                function (): string {
                    $table = OrderTableToolbar::inlineFiltersFor(Livewire::current());

                    if ($table === null) {
                        return '';
                    }

                    return $table->getFiltersTriggerAction()
                        ->badge($table->getActiveFiltersCount())
                        ->alpineClickHandler('areFiltersOpen = !areFiltersOpen')
                        ->extraAttributes([
                            'x-bind:aria-expanded' => 'areFiltersOpen.toString()',
                            'aria-controls' => 'order-list-filters',
                        ], merge: true)
                        ->toHtml();
                }
            )
            // TOOLBAR_AFTER 不传 scopes，通过当前 Livewire 页面限定筛选表单和统计的显示范围。
            ->renderHook(
                TablesRenderHook::TOOLBAR_AFTER,
                function (): string {
                    $livewire = Livewire::current();
                    $table = OrderTableToolbar::inlineFiltersFor($livewire);

                    if ($table === null) {
                        return '';
                    }

                    $filters = view('filament.tables.order-list-filters', ['table' => $table])->render();

                    if (! $livewire instanceof ListOrders) {
                        return $filters;
                    }

                    $summary = $livewire->showOrderSummary ? [
                        'stats' => OrderResource::currencyStats($livewire),
                        'showHeading' => false,
                        'cryptoStats' => CryptoFinanceAccess::allowed(CryptoFinanceAccess::user(), Permissions::CRYPTO_FINANCE_VIEW)
                            ? app(CryptoOrderStatisticsService::class)->summarize($livewire->getFilteredTableQuery()) : [],
                    ] : null;

                    return $filters.view('filament.tables.order-list-summary', ['summary' => $summary])->render();
                }
            )
            ->maxContentWidth('full')
            ->sidebarCollapsibleOnDesktop()
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->recoverable(),
            ]);
    }
}
