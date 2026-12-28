<?php

namespace Tests\Feature\Filament;

use App\Exceptions\BalanceOperationException;
use App\Filament\Resources\MerchantResource\Pages\ListMerchants;
use App\Filament\Resources\MerchantWithdrawalResource\Pages\ListMerchantWithdrawals;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Models\Merchant;
use App\Models\MerchantWithdrawal;
use App\Models\Order;
use App\Models\User;
use App\Services\BalanceService;
use App\Support\Permissions;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

/**
 * 商户列表页的「代发起提现」行动作：平台侧（超管 / 商户级管理员）代商户发起提现。
 * 语义必须和商户自助申请一致——可提现余额转待出款、落 pending 单，不直接放款。
 */
class MerchantWithdrawalRequestTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createMerchantAndApplication();
        $this->merchant->update(['balance' => '1000.00', 'frozen_balance' => '200.00']);

        Filament::setCurrentPanel('admin');
    }

    public function test_super_admin_can_request_a_withdrawal_for_a_merchant(): void
    {
        $admin = $this->platformUser(superAdmin: true);

        $this->callWithdrawal($admin, $this->merchant, [
            'amount' => '300.00',
            'payout_account' => 'TRC20: TXXXX',
            'remark' => '商户电话申请',
        ])->assertHasNoActionErrors();

        $withdrawal = MerchantWithdrawal::query()->withoutGlobalScopes()->sole();

        $this->assertSame($this->merchant->id, $withdrawal->merchant_id);
        $this->assertSame('300.00', (string) $withdrawal->amount);
        $this->assertSame(MerchantWithdrawal::STATUS_PENDING, $withdrawal->status);
        $this->assertSame('TRC20: TXXXX', $withdrawal->payout_account);
        // 代发起也要留痕：申请人记的是平台侧操作人，不是商户自己
        $this->assertSame($admin->id, $withdrawal->requested_by);

        // 待出款增加，保证金和总余额不动——放款要等审核
        $this->merchant->refresh();
        $this->assertSame('200.00', (string) $this->merchant->frozen_balance);
        $this->assertSame('300.00', (string) $this->merchant->pending_withdrawal_balance);
        $this->assertSame('1000.00', (string) $this->merchant->balance);
    }

    public function test_merchant_manager_can_request_for_an_owned_merchant(): void
    {
        $manager = $this->platformUser();
        $this->merchant->update(['owner_id' => $manager->id]);

        $this->callWithdrawal($manager, $this->merchant, ['amount' => '100.00'])
            ->assertHasNoActionErrors();

        $this->assertSame(1, MerchantWithdrawal::query()->withoutGlobalScopes()->count());
    }

    public function test_blocked_platform_request_links_to_only_the_selected_merchants_blocking_orders(): void
    {
        $manager = $this->platformUser();
        $manager->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->merchant->update(['owner_id' => $manager->id]);
        $order = $this->blockingOrder($this->merchant);
        $this->blockingOrder(Merchant::create(['name' => 'Other merchant', 'owner_id' => $manager->id]));
        $this->makeOrder('CLEAR', 'M-CLEAR', ['status' => 'paid']);

        $this->callWithdrawal($manager, $this->merchant, ['amount' => '100.00']);

        $this->assertDatabaseCount('merchant_withdrawals', 0);
        $this->assertBlockingOrdersLink($order, 'admin');
    }

    public function test_blocked_merchant_request_links_to_the_merchant_order_list(): void
    {
        $order = $this->blockingOrder($this->merchant);
        $this->blockingOrder(Merchant::create(['name' => 'Other merchant']));
        $this->makeOrder('CLEAR', 'M-CLEAR', ['status' => 'paid']);
        $user = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $user->givePermissionTo([Permissions::FINANCE_VIEW, Permissions::WITHDRAWALS_REQUEST, Permissions::ORDERS_VIEW]);
        $user->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        Filament::setCurrentPanel('merchant');

        Livewire::actingAs($user)->test(ListMerchantWithdrawals::class)
            ->callAction('requestWithdrawal', ['amount' => '100.00', 'mfa_code' => $this->currentMfaCode($user)]);

        $this->assertDatabaseCount('merchant_withdrawals', 0);
        $this->assertBlockingOrdersLink($order, 'merchant');
    }

    public function test_blocked_payout_links_to_the_withdrawal_merchant_and_keeps_the_request_pending(): void
    {
        $admin = $this->platformUser(superAdmin: true);
        $withdrawal = app(BalanceService::class)->requestWithdrawal($this->merchant, '100.00', $admin);
        $order = $this->blockingOrder($this->merchant);
        $this->blockingOrder(Merchant::create(['name' => 'Other merchant']));

        Livewire::actingAs($admin)->test(ListMerchantWithdrawals::class)
            ->callAction(TestAction::make('approve')->table($withdrawal), ['mfa_code' => $this->currentMfaCode($admin)]);

        $this->assertTrue($withdrawal->refresh()->isPending());
        $this->assertSame('100.00', $this->merchant->refresh()->pending_withdrawal_balance);
        $this->assertBlockingOrdersLink($order, 'admin');
    }

    public function test_blocked_request_does_not_link_to_orders_without_order_access(): void
    {
        $manager = $this->platformUser();
        $this->merchant->update(['owner_id' => $manager->id]);
        $this->blockingOrder($this->merchant);

        $this->callWithdrawal($manager, $this->merchant, ['amount' => '100.00'])
            ->assertNotified(Notification::make()->title(__('settlement.errors.unsettled_reversal'))->danger());
    }

    public function test_merchant_manager_only_sees_merchants_they_own(): void
    {
        $manager = $this->platformUser();
        $this->merchant->update(['owner_id' => $manager->id]);

        $other = Merchant::create([
            'name' => 'Not Mine',
            'contact_person' => 'Someone',
            'contact_phone' => '000',
            'contact_email' => 'someone@example.com',
        ]);

        // getEloquentQuery() 按 owner_id 收窄，别人名下的商户根本不在这张表里，
        // 所以行动作也无从触发——action() 里的 manageableMerchantIds() 是第二道闸。
        Livewire::actingAs($manager)
            ->test(ListMerchants::class)
            ->assertCanSeeTableRecords([$this->merchant])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_amount_above_available_balance_fails_form_validation(): void
    {
        $admin = $this->platformUser(superAdmin: true);

        // 可提现 = 1000 - 200 = 800
        $this->callWithdrawal($admin, $this->merchant, ['amount' => '800.01'])
            ->assertHasActionErrors(['amount']);

        $this->assertSame(0, MerchantWithdrawal::query()->withoutGlobalScopes()->count());
        $this->assertSame('200.00', (string) $this->merchant->refresh()->frozen_balance);
    }

    /**
     * 表单上的 maxValue 只是提示：弹窗打开到提交之间余额可能已经变了。
     * 真正守住钱的是 BalanceService 行锁事务里的那次比较，单独验一遍。
     */
    public function test_service_rejects_an_overdraft_even_if_the_form_is_bypassed(): void
    {
        $admin = $this->platformUser(superAdmin: true);

        $this->expectException(BalanceOperationException::class);

        try {
            app(BalanceService::class)->requestWithdrawal($this->merchant, '800.01', $admin);
        } finally {
            $this->assertSame(0, MerchantWithdrawal::query()->withoutGlobalScopes()->count());
            $this->assertSame('200.00', (string) $this->merchant->refresh()->frozen_balance);
        }
    }

    public function test_a_wrong_two_factor_code_blocks_the_withdrawal(): void
    {
        $admin = $this->platformUser(superAdmin: true);

        $this->blockingOrder($this->merchant);
        $this->callWithdrawal($admin, $this->merchant, ['amount' => '100.00'], mfaCode: '000000')
            ->assertNotified(Notification::make()->title(__('admin.finance.security.invalid_code'))->danger());

        $this->assertSame(0, MerchantWithdrawal::query()->withoutGlobalScopes()->count());
        $this->assertSame('200.00', (string) $this->merchant->refresh()->frozen_balance);
    }

    public function test_action_is_hidden_without_the_withdrawal_request_permission(): void
    {
        $manager = $this->platformUser();
        $manager->syncPermissions([Permissions::MERCHANTS_MANAGE]);
        $this->merchant->update(['owner_id' => $manager->id]);

        Livewire::actingAs($manager)
            ->test(ListMerchants::class)
            ->assertActionHidden(TestAction::make('requestWithdrawal')->table($this->merchant));
    }

    public function test_negative_available_balance_disables_payout_but_allows_rejection(): void
    {
        $admin = $this->platformUser(superAdmin: true);
        $this->merchant->update([
            'balance' => '100.00',
            'frozen_balance' => '0.00',
            'pending_withdrawal_balance' => '200.00',
        ]);
        $withdrawal = MerchantWithdrawal::create([
            'merchant_id' => $this->merchant->id,
            'amount' => '200.00',
            'status' => MerchantWithdrawal::STATUS_PENDING,
            'requested_by' => $admin->id,
            'uses_pending_balance' => true,
        ]);

        Livewire::actingAs($admin)
            ->test(ListMerchantWithdrawals::class)
            ->assertActionDisabled(TestAction::make('approve')->table($withdrawal))
            ->assertActionEnabled(TestAction::make('reject')->table($withdrawal));
    }

    private function blockingOrder(Merchant $merchant): Order
    {
        $order = $this->makeOrder('BLOCK-'.$merchant->id, 'M-BLOCK-'.$merchant->id, [
            'merchant_id' => $merchant->id, 'status' => 'paid',
        ]);
        $order->accountingTasks()->create(['merchant_id' => $merchant->id, 'type' => 'refund', 'status' => 'manual_review']);

        return $order;
    }

    private function assertBlockingOrdersLink(Order $order, string $panel): void
    {
        $notifications = Livewire::test(Notifications::class)
            ->assertSee(__('settlement.errors.unsettled_reversal'))
            ->assertSee(__('settlement.withdrawal.view_related_orders'));
        $action = collect($notifications->instance()->notifications->sole()->getActions())->sole();
        $this->assertTrue($action->isButton());
        $url = $action->getUrl();
        $this->assertNotNull($url);
        $notifications->assertSeeHtml('href="'.e($url).'"');
        $this->assertSame(OrderResource::getUrl('index', panel: $panel), explode('?', $url)[0]);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);

        Livewire::withQueryParams($params)->test(ListOrders::class)
            ->assertSet('tableFilters.pending_reversal_settlement.value', 'pending')
            ->assertCountTableRecords(1)
            ->assertCanSeeTableRecords([$order]);
    }

    /** 调用商户列表行上的「代发起提现」动作，默认带上一枚当前有效的 TOTP 验证码。 */
    private function callWithdrawal(User $user, Merchant $merchant, array $data, ?string $mfaCode = null)
    {
        return Livewire::actingAs($user)
            ->test(ListMerchants::class)
            ->callAction(
                TestAction::make('requestWithdrawal')->table($merchant),
                [...$data, 'mfa_code' => $mfaCode ?? $this->currentMfaCode($user)],
            );
    }

    /**
     * 平台侧账号：merchant_id 为 NULL；超管靠 Gate::before 全通权限，
     * 商户级管理员显式授予 withdrawals.request。两者都绑定验证器，
     * 否则 FinanceSecurity 会先一步拦下所有资金操作。
     */
    private function platformUser(bool $superAdmin = false): User
    {
        $user = User::create([
            'name' => $superAdmin ? 'Root' : 'Manager',
            'email' => $superAdmin ? 'root@example.com' : 'manager@example.com',
            'password' => bcrypt('secret'),
            'is_super_admin' => $superAdmin,
        ]);

        if (! $superAdmin) {
            $user->givePermissionTo([Permissions::MERCHANTS_MANAGE, Permissions::WITHDRAWALS_REQUEST]);
        }

        $user->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());

        return $user;
    }

    private function currentMfaCode(User $user): string
    {
        return app(AppAuthentication::class)->getCurrentCode($user, $user->getAppAuthenticationSecret());
    }
}
