<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\AdminResource\Pages\EditAdmin;
use App\Filament\Resources\AdminResource\Pages\ListAdmins;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\CryptoWalletAccessService;
use App\Services\CryptoWalletImportService;
use App\Services\MerchantRoleProvisioningService;
use App\Services\PlatformRoleProvisioningService;
use App\Support\Permissions;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Database\Seeders\PermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestView;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FAQRCode\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class CryptoWalletAccessActionTest extends TestCase
{
    use CreatesTestOrders;
    use LazilyRefreshDatabase;

    private User $super;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://wallet.example.test']);
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $clock = \Mockery::mock(Google2FA::class)->makePartial();
        $clock->shouldReceive('getTimestamp')->andReturnUsing(fn (): int => intdiv(now()->getTimestamp(), 30));
        $this->app->instance(Google2FA::class, $clock);
        $this->super = $this->operator(super: true);
        $this->actingAs($this->super);
        Filament::setCurrentPanel('admin');
    }

    #[TestWith(['zh_CN', '主网只读', '立即停签', '仅获授权的本商户人员', '代理仅能配对', '超级管理员仅能配对'])]
    #[TestWith(['en', 'Mainnet is read-only', 'Stop signing', 'Only authorized staff', 'As a merchant manager', 'As a super administrator'])]
    public function test_guide_explains_the_viewers_custody_without_granting_wallet_access(
        string $locale, string $status, string $stop, string $merchant, string $agent, string $super,
    ): void {
        $this->app->setLocale($locale);
        $method = $this->importWallet($this->super, 'system');
        $method->assignedMerchants()->attach($this->merchant);
        $manager = $this->operator();
        $staff = $this->operator($this->merchant->id);
        $manager->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $staff->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::wallet());

        $page = Livewire::test(ListPaymentMethods::class)
            ->mountAction('walletSweepGuide')->assertActionMounted('walletSweepGuide');
        (new TestView($page->instance()->getMountedAction()->getModalContent()))
            ->assertSee($super)->assertSee($status)->assertSee($stop)->assertSee('verify:release')
            ->assertSee('BTC Testnet3')->assertSee('LTC')->assertSee('Sepolia')->assertSee('USDT-ERC20')
            ->assertSee('USDT-TRC20')->assertSee('Shasta')->assertSee('sscpay-wallet-networks.png')
            ->assertDontSee('wallet_access_ui.guide.');

        $this->actingAs($manager);
        $page = Livewire::test(ListPaymentMethods::class)->mountAction('walletSweepGuide');
        (new TestView($page->instance()->getMountedAction()->getModalContent()))->assertSee($agent)->assertDontSee($super);

        $this->actingAs($staff);
        Filament::setCurrentPanel('merchant');
        $page = Livewire::test(ListPaymentMethods::class)
            ->assertCanSeeTableRecords([$method])
            ->assertActionHidden(TestAction::make('pairWallet')->table($method))
            ->assertActionHidden(TestAction::make('exportWallet')->table($method))
            ->assertActionHidden(TestAction::make('revokeWallet')->table($method))
            ->mountAction('walletSweepGuide')->assertNotDispatched('wallet-pairing-issued');
        (new TestView($page->instance()->getMountedAction()->getModalContent()))
            ->assertSee($merchant)->assertDontSee($super)->assertDontSee($method->config['extended_public_key']);
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
        $this->assertDatabaseCount('crypto_wallet_access_logs', 0);
    }

    public function test_pairing_code_is_transient_and_the_super_admin_can_only_revoke_a_merchant_wallet(): void
    {
        $method = $this->importWallet($this->super, $this->merchant->id);
        $actor = $this->operator($this->merchant->id);
        $actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_PAIR);
        $this->actingAs($actor);
        Filament::setCurrentPanel('merchant');
        $pair = TestAction::make('pairWallet')->table($method);
        $export = TestAction::make('exportWallet')->table($method);
        $revoke = TestAction::make('revokeWallet')->table($method);
        $page = Livewire::test(ListPaymentMethods::class)
            ->assertActionVisible($pair)->assertActionHidden($export)
            ->mountAction($pair)->assertActionMounted($pair)
            ->assertActionDataSet(['merchant_id' => $this->merchant->id])
            ->setActionData(['mfa_code' => 'invalid'])->callMountedAction()
            ->assertHasActionErrors(['mfa_code'])->assertNotDispatched('wallet-pairing-issued');
        $this->assertDatabaseCount('crypto_wallet_devices', 0);

        $page->setActionData(['mfa_code' => $this->code($actor)])->callMountedAction()
            ->assertHasNoActionErrors()->assertSet('walletPairingIssued', true)
            ->assertDispatched('wallet-pairing-issued', function (string $event, array $params) use (&$payload): bool {
                $payload = json_decode($params['payload'], true, flags: JSON_THROW_ON_ERROR);

                return $payload['origin'] === 'https://wallet.example.test'
                    && $payload['binding']['merchant_id'] === (string) $this->merchant->id;
            });
        $this->assertSame(hash('sha256', $payload['code']), DB::table('crypto_wallet_devices')->sole()->code_hash);
        $this->assertStringNotContainsString($payload['code'], json_encode($page->instance()->mountedActions, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($payload['code'], $page->html());
        $this->assertNull($page->instance()->mountedActions[0]['data']['mfa_code'] ?? null);
        $page->call('unmountAction')->mountAction($pair)->assertSet('walletPairingIssued', false);

        $this->actingAs($this->super);
        Filament::setCurrentPanel('admin');
        Livewire::test(ListPaymentMethods::class)
            ->assertActionHidden($pair)->assertActionHidden($export)->assertActionVisible($revoke)
            ->callAction($revoke, data: ['mfa_code' => $this->code($this->super)])
            ->assertHasNoActionErrors()->assertNotified();
        $device = DB::table('crypto_wallet_devices')->sole();
        $this->assertNotNull($device->revoked_at);
        $this->assertNull($device->code_hash);
    }

    public function test_an_export_only_operator_can_download_a_list_but_cannot_pair(): void
    {
        $method = $this->importWallet($this->super, $this->merchant->id);
        $actor = $this->operator($this->merchant->id);
        $actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_EXPORT);
        $this->actingAs($actor);
        Filament::setCurrentPanel('merchant');
        Livewire::test(ListPaymentMethods::class)
            ->assertActionHidden(TestAction::make('pairWallet')->table($method))
            ->assertActionVisible(TestAction::make('revokeWallet')->table($method))
            ->callAction(TestAction::make('exportWallet')->table($method), data: [
                'merchant_id' => $this->merchant->id, 'mfa_code' => $this->code($actor),
            ])->assertHasNoActionErrors()->assertFileDownloaded('sscpay-wallet-addresses.json')
            ->assertNotDispatched('wallet-pairing-issued');
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['actor_id' => $actor->id, 'operation' => 'export']);
    }

    public function test_a_system_channel_requires_an_explicit_merchant_selection_and_rejects_other_merchants(): void
    {
        $method = $this->importWallet($this->super, 'system');
        $method->assignedMerchants()->attach($this->merchant);
        $pair = TestAction::make('pairWallet')->table($method);
        $page = Livewire::test(ListPaymentMethods::class)->mountAction($pair)
            ->assertActionDataSet(['merchant_id' => null])
            ->setActionData(['mfa_code' => $this->code($this->super)])->callMountedAction()
            ->assertHasActionErrors(['merchant_id' => 'required'])
            ->setActionData(['merchant_id' => $this->merchant->id + 100])->callMountedAction()
            ->assertHasActionErrors(['merchant_id'])->assertNotDispatched('wallet-pairing-issued');
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
        $page->setActionData(['merchant_id' => $this->merchant->id, 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasNoActionErrors()->assertDispatched('wallet-pairing-issued');
        $this->assertDatabaseHas('crypto_wallet_devices', ['actor_id' => $this->super->id, 'merchant_id' => $this->merchant->id]);

        $page->call('unmountAction')->mountAction(TestAction::make('revokeWallet')->table($method))
            ->setActionData(['mfa_code' => $this->code($this->super)])->callMountedAction()
            ->assertHasActionErrors(['merchant_id' => 'required']);
        $this->assertNull(DB::table('crypto_wallet_devices')->sole()->revoked_at);
        $page->setActionData(['merchant_id' => $this->merchant->id, 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified();
        $this->assertNotNull(DB::table('crypto_wallet_devices')->sole()->revoked_at);
    }

    public function test_super_grants_only_one_manager_then_removing_pair_revokes_existing_devices(): void
    {
        $manager = $this->operator();
        $other = $this->operator();
        $role = app(PlatformRoleProvisioningService::class)->provisionMerchantManagerRole();
        $manager->assignRole($role);
        $other->assignRole($role);
        $manager->givePermissionTo(Permissions::COMBINED_ORDERS_CONFIRM);
        $action = TestAction::make('walletPermissions')->table($manager);
        $page = Livewire::test(ListAdmins::class)
            ->assertActionHidden(TestAction::make('walletPermissions')->table($this->super))
            ->mountAction($action)->assertActionDataSet(['permissions' => []])
            ->setActionData(['permissions' => Permissions::wallet(), 'mfa_code' => 'invalid'])
            ->callMountedAction()->assertHasActionErrors(['mfa_code']);
        $this->assertFalse($manager->fresh()->can(Permissions::CRYPTO_WALLET_PAIR));
        $page->setActionData(['permissions' => Permissions::wallet(), 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified();
        $this->seed(PermissionSeeder::class);
        foreach (Permissions::wallet() as $name) {
            $this->assertTrue($manager->fresh()->hasDirectPermission($name));
            $this->assertFalse($other->fresh()->can($name));
        }

        $this->actingAs($manager->fresh());
        Livewire::test(ListAdmins::class)->assertForbidden();
        $method = $this->importWallet($manager, 'system');
        $this->merchant->update(['owner_id' => $manager->id]);
        $method->assignedMerchants()->attach($this->merchant);
        app(CryptoWalletAccessService::class)->pair($manager, $method, $this->merchant->id, $this->code($manager));

        $this->actingAs($this->super);
        Livewire::test(ListPaymentMethods::class)
            ->assertActionHidden(TestAction::make('pairWallet')->table($method))
            ->assertActionHidden(TestAction::make('exportWallet')->table($method))
            ->assertActionVisible(TestAction::make('revokeWallet')->table($method));
        Livewire::test(ListAdmins::class)->callAction($action, data: [
            'permissions' => [], 'mfa_code' => $this->code($this->super),
        ])->assertHasNoActionErrors()->assertNotified();
        $this->assertNotNull(DB::table('crypto_wallet_devices')->sole()->revoked_at);
        $this->assertEquals([Permissions::COMBINED_ORDERS_CONFIRM], $manager->fresh()->permissions->pluck('name')->all());
    }

    #[TestWith([Permissions::PAYMENT_METHODS_MANAGE])]
    #[TestWith([Permissions::CRYPTO_WALLET_PAIR])]
    public function test_removing_required_role_permissions_revokes_devices_unless_other_grants_remain(string $permission): void
    {
        $roles = app(MerchantRoleProvisioningService::class);
        $templates = array_map(fn (array $definition): array => $definition['permissions'], $roles->definitions());
        $templates['payment_channel_admin'][] = Permissions::CRYPTO_WALLET_PAIR;
        $roles->saveAndSync($templates);
        $role = Role::query()->where('merchant_id', $this->merchant->id)
            ->where('name', MerchantRoleProvisioningService::PAYMENT_CHANNEL_ADMIN_LABEL)->sole();
        $method = $this->importWallet($this->super, $this->merchant->id);
        $actor = $this->operator($this->merchant->id);
        $other = $this->operator($this->merchant->id);
        $other->givePermissionTo($permission);
        foreach ([$actor, $other] as $operator) {
            $operator->assignRole($role);
            app(CryptoWalletAccessService::class)->pair($operator, $method, $this->merchant->id, $this->code($operator));
        }

        $original = $templates;
        $templates['payment_channel_admin'] = array_values(array_diff($templates['payment_channel_admin'], [$permission]));
        $roles->saveAndSync($templates);
        $roles->saveAndSync($original);
        $this->assertNotNull(DB::table('crypto_wallet_devices')->where('actor_id', $actor->id)->sole()->revoked_at);
        $this->assertNull(DB::table('crypto_wallet_devices')->where('actor_id', $other->id)->sole()->revoked_at);
    }

    #[TestWith(['roles'])]
    #[TestWith(['merchant_id'])]
    #[TestWith(['status'])]
    public function test_merchant_user_edits_invalidate_devices_only_when_scope_or_access_changes(string $field): void
    {
        $method = $this->importWallet($this->super, $this->merchant->id);
        $actor = $this->operator($this->merchant->id);
        $role = Role::query()->where('merchant_id', $this->merchant->id)
            ->where('name', MerchantRoleProvisioningService::PAYMENT_CHANNEL_ADMIN_LABEL)->sole();
        $role->givePermissionTo(Permissions::CRYPTO_WALLET_PAIR);
        $actor->assignRole($role);
        if ($field === 'merchant_id') {
            $actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_PAIR);
        }
        app(CryptoWalletAccessService::class)->pair($actor, $method, $this->merchant->id, $this->code($actor));
        Livewire::test(EditUser::class, ['record' => $actor->id])->fillForm(['name' => 'New name'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull(DB::table('crypto_wallet_devices')->sole()->revoked_at);
        $change = match ($field) {
            'roles' => ['roles' => []],
            'merchant_id' => ['merchant_id' => Merchant::query()->create(['name' => 'Another merchant'])->id, 'roles' => []],
            'status' => ['status' => false],
        };
        Livewire::test(EditUser::class, ['record' => $actor->id])->fillForm($change)
            ->call('save')->assertHasNoFormErrors();
        $this->assertNotNull(DB::table('crypto_wallet_devices')->sole()->revoked_at);
    }

    #[TestWith(['is_super_admin'])]
    #[TestWith(['status'])]
    public function test_platform_account_demotion_or_disable_revokes_devices(string $field): void
    {
        $method = $this->importWallet($this->super, 'system');
        $method->assignedMerchants()->attach($this->merchant);
        $this->super->givePermissionTo(Permissions::CRYPTO_WALLET_PAIR);
        app(CryptoWalletAccessService::class)->pair($this->super, $method, $this->merchant->id, $this->code($this->super));
        $this->actingAs($this->operator(super: true));
        Livewire::test(EditAdmin::class, ['record' => $this->super->id])
            ->fillForm([$field => false])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNotNull(DB::table('crypto_wallet_devices')->sole()->revoked_at);
    }

    public function test_a_manager_cannot_grant_wallet_permissions_to_another_manager(): void
    {
        $this->expectException(AuthorizationException::class);
        app(PlatformRoleProvisioningService::class)->syncWalletPermissions($this->operator(), $this->operator(), [
            'permissions' => Permissions::wallet(), 'mfa_code' => $this->code($this->super),
        ]);
    }

    private function operator(?int $merchantId = null, bool $super = false): User
    {
        $user = User::factory()->create(['is_super_admin' => $super, 'status' => true, 'merchant_id' => $merchantId]);
        $user->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());

        return $user;
    }

    private function code(User $actor): string
    {
        $this->travel(31)->seconds();

        return app(AppAuthentication::class)->getCurrentCode($actor, $actor->getAppAuthenticationSecret());
    }

    private function importWallet(User $actor, int|string $merchantId): PaymentMethod
    {
        $imports = app(CryptoWalletImportService::class);
        $preview = $imports->preview($actor, file_get_contents(base_path('wallet/test/fixtures/mainnet.json')));
        $result = $imports->import($actor, $preview, [
            'merchant_id' => $merchantId, 'selected' => ['crypto_tron_usdt'], 'mfa_code' => $this->code($actor), 'prefix' => 'Wallet',
        ]);

        return PaymentMethod::query()->findOrFail($result[0]['payment_method_id']);
    }
}
