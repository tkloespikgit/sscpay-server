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
use Illuminate\Validation\ValidationException;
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

        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->mountAction('walletSweepGuide')->assertActionMounted('walletSweepGuide');
        (new TestView($page->instance()->getMountedAction()->getModalContent()))
            ->assertSee($super)->assertSee($status)->assertSee($stop)->assertSee('verify:release')
            ->assertSee(__('wallet_access_ui.guide.steps.device.body'))->assertSee(__('wallet_access_ui.guide.steps.nodes.body'))
            ->assertSee(__('wallet_access_ui.guide.steps.report.body'))
            ->assertSee('BTC Testnet3')->assertSee('LTC')->assertSee('Sepolia')->assertSee('USDT-ERC20')
            ->assertSee('USDT-TRC20')->assertSee('Shasta')->assertSee('wallet-tutorial/overview.png')
            ->assertDontSee('wallet_access_ui.guide.');

        $this->actingAs($manager);
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->mountAction('walletSweepGuide');
        (new TestView($page->instance()->getMountedAction()->getModalContent()))->assertSee($agent)->assertDontSee($super);

        $this->actingAs($staff);
        Filament::setCurrentPanel('merchant');
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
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
        config(['app.wallet_base_url' => 'https://api.example.test']);
        $method = $this->importWallet($this->super, $this->merchant->id);
        $actor = $this->operator($this->merchant->id);
        $actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_PAIR);
        $this->actingAs($actor);
        Filament::setCurrentPanel('merchant');
        $pair = TestAction::make('pairWallet')->table($method);
        $export = TestAction::make('exportWallet')->table($method);
        $revoke = TestAction::make('revokeWallet')->table($method);
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->assertActionVisible($pair)->assertActionHidden($export)
            ->mountAction($pair)->assertActionMounted($pair)
            ->assertActionDataSet(['merchant_id' => $this->merchant->id])
            ->setActionData(['mfa_code' => 'invalid'])->callMountedAction()
            ->assertHasActionErrors(['mfa_code'])->assertNotDispatched('wallet-pairing-issued');
        $this->assertDatabaseCount('crypto_wallet_devices', 0);

        $page->setActionData(['mfa_code' => $this->code($actor)])->callMountedAction()
            ->assertHasNoActionErrors()->assertSet('walletPairingIssued', true)
            ->assertMountedActionModalSee('https://api.example.test')
            ->assertDispatched('wallet-pairing-issued', function (string $event, array $params) use (&$payload): bool {
                $payload = json_decode($params['payload'], true, flags: JSON_THROW_ON_ERROR);

                return $payload['origin'] === 'https://api.example.test'
                    && $payload['binding']['merchant_id'] === (string) $this->merchant->id;
            });
        $this->assertSame(hash('sha256', $payload['code']), DB::table('crypto_wallet_devices')->sole()->code_hash);
        $page->assertMountedActionModalDontSee($payload['code']);
        $this->assertStringNotContainsString($payload['code'], json_encode($page->instance()->mountedActions, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($payload['code'], $page->html());
        $this->assertNull($page->instance()->mountedActions[0]['data']['mfa_code'] ?? null);
        $page->call('unmountAction')->mountAction($pair)->assertSet('walletPairingIssued', false);

        $this->actingAs($this->super);
        Filament::setCurrentPanel('admin');
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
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
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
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
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->mountAction($pair)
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

    public function test_read_only_pairing_filters_assets_by_merchant_and_clears_old_choices(): void
    {
        $this->app->setLocale('en');
        $tron = $this->importWallet($this->super, 'system');
        $erc = $this->importWallet($this->super, 'system', 'crypto_ethereum_usdt');
        $other = Merchant::create(['name' => 'Other merchant', 'status' => true]);
        $tron->assignedMerchants()->attach([$this->merchant->id, $other->id]);
        $erc->assignedMerchants()->attach($this->merchant);
        $additional = [(string) $erc->id];
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->mountAction(TestAction::make('pairWallet')->table($tron))
            ->assertMountedActionModalSee(['USDT-TRC20 · TRON mainnet', 'Owner account #'.$this->super->id])
            ->assertMountedActionModalDontSee('USDT-ERC20')
            ->setActionData(['merchant_id' => $this->merchant->id])
            ->assertMountedActionModalSee('USDT-ERC20 · Ethereum mainnet')
            ->setActionData(['additional_method_ids' => $additional])
            ->setActionData(['merchant_id' => $other->id])
            ->assertActionDataSet(['additional_method_ids' => []])
            ->assertMountedActionModalDontSee('USDT-ERC20');

        $page->setActionData(['merchant_id' => $this->merchant->id])
            ->setActionData(['additional_method_ids' => $additional, 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertDispatched('wallet-pairing-issued', function (string $event, array $params): bool {
                $package = json_decode($params['payload'], true, flags: JSON_THROW_ON_ERROR);

                return $package['mode'] === 'readonly' && count($package['pairings']) === 2
                    && $params['grant'] === 'Read-only for merchant #'.$this->merchant->id;
            });
        $this->assertDatabaseCount('crypto_wallet_devices', 2);
        $this->assertDatabaseMissing('crypto_wallet_devices', ['merchant_id' => $other->id]);
    }

    public function test_channel_pairing_shows_all_five_assets_and_keeps_codes_out_of_the_page_and_form(): void
    {
        $this->app->setLocale('zh_CN');
        $tron = $this->importWallet($this->super, 'system');
        $tron->update(['is_active' => true]);
        $ids = [];
        foreach (['crypto_bitcoin_btc', 'crypto_litecoin_ltc', 'crypto_ethereum_eth', 'crypto_ethereum_usdt'] as $tag) {
            $method = $this->importWallet($this->super, 'system', $tag);
            $method->update(['is_active' => true]);
            $ids[] = (string) $method->id;
        }
        $assets = ['USDT-TRC20 · TRON 主网', 'BTC · Bitcoin 主网', 'LTC · Litecoin 主网', 'ETH · Ethereum 主网', 'USDT-ERC20 · Ethereum 主网'];
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->mountAction(TestAction::make('pairWalletChannel')->table($tron))
            ->assertMountedActionModalSee($assets)
            ->setActionData(['additional_method_ids' => $ids, 'include_future_merchants' => true, 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertMountedActionModalSee(['复制全部配对内容', '剩余时间'])
            ->assertDispatched('wallet-pairing-issued', function (string $event, array $params) use (&$codes, $assets, $tron, $ids): bool {
                $package = json_decode($params['payload'], true, flags: JSON_THROW_ON_ERROR);
                $codes = array_column($package['pairings'], 'code');

                return $params['grant'] === '渠道手动归集' && $package['mode'] === 'manual'
                    && $params['expiresAt'] === now()->timestamp + 300
                    && $params['channels'] === array_map(fn (string $asset, string $id): string => $asset.' · #'.$id, $assets, [(string) $tron->id, ...$ids]);
            });

        $this->assertCount(5, $codes);
        $this->assertDatabaseCount('crypto_wallet_devices', 5);
        $form = json_encode($page->instance()->mountedActions, JSON_THROW_ON_ERROR);
        foreach ($codes as $code) {
            $this->assertStringNotContainsString($code, $page->html());
            $this->assertStringNotContainsString($code, $form);
        }
        $page->call('unmountAction')->mountAction(TestAction::make('walletDevices')->table($tron))
            ->assertMountedActionModalSee(['USDT-TRC20 · TRON 主网', '渠道手动归集', '待配对'])
            ->call('unmountAction')->mountAction(TestAction::make('replaceWalletDevice')->table($tron))
            ->assertMountedActionModalDontSee(__('wallet_access_ui.additional'));
    }

    public function test_merchant_can_authorize_only_its_own_mainnet_wallet_with_explicit_consent(): void
    {
        $method = $this->importWallet($this->super, $this->merchant->id);
        $method->update(['is_active' => true]);
        $pair = TestAction::make('pairWalletChannel')->table($method);
        $actor = $this->operator($this->merchant->id);
        $actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_PAIR);
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertActionHidden($pair);
        $this->actingAs($actor);
        Filament::setCurrentPanel('merchant');
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertActionHidden($pair);
        $actor->givePermissionTo(Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK);
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->mountAction($pair)->assertActionMounted($pair)
            ->assertMountedActionModalSee(__('wallet_access_ui.merchant_confirm'))
            ->assertMountedActionModalDontSee(__('wallet_access_ui.channel_confirm'))
            ->setActionData(['include_future_merchants' => true, 'allow_automatic' => true, 'mfa_code' => $this->code($actor)])
            ->callMountedAction()->assertHasActionErrors(['confirm_merchant'])->assertNotDispatched('wallet-pairing-issued');
        $this->assertDatabaseCount('crypto_wallet_devices', 0);

        $page->setActionData(['confirm_merchant' => true, 'allow_automatic' => true, 'mfa_code' => $this->code($actor)])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertDispatched('wallet-pairing-issued', function (string $event, array $params) use (&$payload): bool {
                $payload = json_decode($params['payload'], true, flags: JSON_THROW_ON_ERROR);

                return $payload['binding']['owner'] === 'merchant:'.$this->merchant->id
                    && $payload['binding']['merchant_id'] === (string) $this->merchant->id;
            })->call('unmountAction');
        $this->activateChannelDevice($payload['code']);
        $this->assertDatabaseHas('crypto_wallet_devices', [
            'actor_id' => $actor->id, 'merchant_id' => $this->merchant->id, 'assignment_id' => null,
            'payment_method_id' => $method->id, 'sweep_mode' => 'automatic', 'expires_at' => null,
        ]);
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->mountAction(TestAction::make('walletDevices')->table($method))
            ->assertMountedActionModalSee(__('wallet_access_ui.device.automatic'))
            ->assertMountedActionModalSee(__('wallet_access_ui.device.no_expiry'))
            ->call('unmountAction');
        $page->callAction(TestAction::make('pauseWalletChannel')->table($method), data: ['mfa_code' => $this->code($actor)])
            ->assertHasNoActionErrors()->assertNotified();
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->callAction(TestAction::make('resumeWalletChannel')->table($method), data: ['mfa_code' => $this->code($actor)])
            ->assertHasNoActionErrors()->assertNotified();
        $this->assertDatabaseHas('crypto_wallet_access_logs', [
            'operation' => 'resume-channel', 'actor_id' => $actor->id, 'merchant_id' => $this->merchant->id,
        ]);
    }

    public function test_channel_authorization_requires_explicit_consent_and_is_distinct_from_per_merchant_pairing(): void
    {
        $method = $this->importWallet($this->super, 'system');
        $pair = TestAction::make('pairWalletChannel')->table($method);
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertActionHidden($pair);
        $method->update(['is_active' => true]);
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->mountAction($pair)->assertActionMounted($pair)
            ->setActionData(['include_future_merchants' => false, 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasActionErrors(['include_future_merchants'])
            ->setActionData(['include_future_merchants' => true, 'mfa_code' => 'invalid'])
            ->callMountedAction()->assertHasActionErrors(['mfa_code'])->assertNotDispatched('wallet-pairing-issued');
        $this->assertDatabaseCount('crypto_wallet_devices', 0);

        foreach ([str_repeat('机', 65), "Mac\nA", "Mac\u{202E}A"] as $invalid) {
            $page->setActionData(['include_future_merchants' => true, 'device_name' => $invalid, 'mfa_code' => $this->code($this->super)])
                ->callMountedAction()->assertHasActionErrors(['device_name'])->assertNotDispatched('wallet-pairing-issued');
        }
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
        $name = '财务室 <b>Mac</b>';
        $page->setActionData(['include_future_merchants' => true, 'device_name' => $name, 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasNoActionErrors()
            ->assertDispatched('wallet-pairing-issued', function (string $event, array $params) use (&$payload): bool {
                $payload = json_decode($params['payload'], true, flags: JSON_THROW_ON_ERROR);

                return $payload['binding']['merchant_id'] === 'channel'
                    && $payload['binding']['owner'] === 'user:'.$this->super->id;
            });
        $device = DB::table('crypto_wallet_devices')->sole();
        $this->assertNull($device->merchant_id);
        $this->assertNull($device->assignment_id);
        $this->assertSame($name, $device->device_name);
        $this->assertArrayNotHasKey('device_name', $payload);
        $this->assertSame(hash('sha256', $payload['code']), $device->code_hash);
        $this->assertStringNotContainsString($payload['code'], $page->html());
        $this->assertNull($page->instance()->mountedActions[0]['data']['mfa_code'] ?? null);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['actor_id' => $this->super->id, 'operation' => 'issue-channel', 'device_id' => $device->id]);
        $page->call('unmountAction')->assertSee(__('crypto.wallet_checkout.channel_pending'));

        $method->assignedMerchants()->attach($this->merchant);
        $access = app(CryptoWalletAccessService::class);
        $channel = $access->channelScope($this->super->id, $method->id);
        $this->assertTrue($channel['can_sweep_check']);
        $this->assertSame('manual', $device->sweep_mode);
        $this->assertSame($device->binding_hash, $access->deviceHash($channel['binding'], $device));
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->mountAction(TestAction::make('walletDevices')->table($method))
            ->assertMountedActionModalSee('#'.$device->id.' · '.$name)->assertMountedActionModalDontSee($name, false)
            ->assertMountedActionModalSee(__('wallet_access_ui.device.manual'))->assertMountedActionModalSee(__('wallet_access_ui.device.pending'))
            ->assertMountedActionModalDontSee($payload['code'])->assertMountedActionModalDontSee($device->code_hash);
        $access->pair($this->super, $method, $this->merchant->id, $this->code($this->super));
        $single = $access->scope($this->super->id, $method->id, $this->merchant->id, Permissions::CRYPTO_WALLET_PAIR);
        $this->assertFalse($single['can_sweep_check']);
        $this->assertNotSame($channel['binding']['ref'], $single['binding']['ref']);
        $this->assertSame([$this->merchant->id], array_keys($access->revocationTargets($this->super, $method)));
        $this->assertSame(1, $access->revoke($this->super, $method, $this->code($this->super), $this->merchant->id));
        $this->assertDatabaseHas('crypto_wallet_devices', ['id' => $device->id, 'revoked_at' => null]);
        $this->assertSame(1, $access->revoke($this->super, $method, $this->code($this->super)));
        $this->assertDatabaseMissing('crypto_wallet_devices', ['revoked_at' => null]);
    }

    public function test_device_replacement_requires_separate_confirmation_and_totp_and_preserves_revocation_history(): void
    {
        $method = $this->importWallet($this->super, 'system');
        $method->update(['is_active' => true]);
        $method->assignedMerchants()->attach($this->merchant);
        $access = app(CryptoWalletAccessService::class);
        $access->pairChannel($this->super, $method, $this->code($this->super), true);
        $access->pair($this->super, $method, $this->merchant->id, $this->code($this->super));
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->mountAction(TestAction::make('replaceWalletDevice')->table($method))
            ->setActionData(['include_future_merchants' => true, 'confirm_replacement' => false, 'mfa_code' => $this->code($this->super)])
            ->callMountedAction()->assertHasActionErrors(['confirm_replacement'])
            ->setActionData(['confirm_replacement' => true, 'mfa_code' => 'invalid'])
            ->callMountedAction()->assertHasActionErrors(['mfa_code'])->assertNotDispatched('wallet-pairing-issued');
        $this->assertDatabaseMissing('crypto_wallet_devices', ['code_hash' => null]);
        $page->setActionData([
            'include_future_merchants' => true, 'confirm_replacement' => true, 'device_name' => '财务室新机',
            'allow_automatic' => true, 'mfa_code' => $this->code($this->super),
        ])->callMountedAction()->assertHasNoActionErrors()->assertDispatched('wallet-pairing-issued');
        $this->assertDatabaseHas('crypto_wallet_access_logs', [
            'operation' => 'replace-device', 'actor_id' => $this->super->id, 'item_count' => 2,
        ]);
        $this->assertDatabaseCount('crypto_wallet_devices', 3);
        $this->assertSame('automatic', DB::table('crypto_wallet_devices')->whereNull('revoked_at')->sole()->sweep_mode);
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->mountAction(TestAction::make('walletDevices')->table($method))
            ->assertMountedActionModalSee('财务室新机')
            ->assertMountedActionModalSee(__('wallet_access_ui.device.automatic'))->assertMountedActionModalSee(__('wallet_access_ui.device.revoked'));
    }

    #[TestWith([false, 'zh_CN'])]
    #[TestWith([true, 'en'])]
    public function test_only_owner_can_resume_the_same_paired_device_with_totp_after_a_pause(bool $automatic, string $locale): void
    {
        $this->app->setLocale($locale);
        $owner = $this->operator();
        $owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::wallet());
        $method = $this->importWallet($owner, 'system');
        $method->update(['is_active' => true]);
        $access = app(CryptoWalletAccessService::class);
        $payload = $access->pairChannel($owner, $method, $this->code($owner), true, $automatic, deviceName: $automatic ? 'Finance Mac' : null);
        $this->activateChannelDevice(json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['code']);
        $device = DB::table('crypto_wallet_devices')->sole();
        $label = '#'.$device->id.($automatic ? ' · Finance Mac' : '');
        $fingerprint = hash('sha256', base64_decode($device->public_key, true));
        $this->travel(31)->days();
        $pause = TestAction::make('pauseWalletChannel')->table($method);
        $resume = TestAction::make('resumeWalletChannel')->table($method);
        $revoke = TestAction::make('revokeWalletChannel')->table($method);
        $pair = TestAction::make('pairWalletChannel')->table($method);
        $devices = TestAction::make('walletDevices')->table($method);
        $pairedLabel = __('crypto.wallet_checkout.'.($automatic ? 'channel_automatic' : 'channel_paired'));
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertSee($pairedLabel)->assertActionHidden($resume)
            ->callAction($pause, data: ['mfa_code' => $this->code($this->super)])
            ->assertHasNoActionErrors()->assertActionHidden($resume)->assertActionHidden($pause)
            ->assertActionVisible($revoke)->assertActionHidden($devices)->assertActionHidden($pair);
        $this->assertDatabaseHas('crypto_wallet_devices', [
            'id' => $device->id, 'token_hash' => $device->token_hash, 'revoked_at' => null, 'expires_at' => null,
        ]);

        $this->actingAs($owner);
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertSee(__('crypto.wallet_checkout.channel_paused'))
            ->assertSee(__('crypto.wallet_checkout.resume_'.($automatic ? 'automatic' : 'manual')))
            ->assertActionHidden($pair)->assertActionVisible(TestAction::make('replaceWalletDevice')->table($method))
            ->mountAction($devices)->assertMountedActionModalSee(__('wallet_access_ui.device.paused'))
            ->assertMountedActionModalSee([$label, $fingerprint])
            ->assertMountedActionModalSee(__('wallet_access_ui.device.no_expiry'))
            ->assertMountedActionModalDontSee($device->token_hash)->call('unmountAction')
            ->mountAction($resume)->assertActionMounted($resume)
            ->assertMountedActionModalSee([$label, $fingerprint])
            ->assertMountedActionModalSee(__('wallet_access_ui.device.'.$device->sweep_mode))
            ->setActionData(['mfa_code' => 'invalid'])->callMountedAction()->assertHasActionErrors(['mfa_code']);
        $this->assertNotNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        $page->setActionData(['mfa_code' => $this->code($owner)])->callMountedAction()->assertHasNoActionErrors()
            ->assertNotified(__('wallet_access_ui.channel_resumed'))->assertNotDispatched('wallet-pairing-issued')
            ->assertSee($pairedLabel)->assertActionHidden($resume)->assertActionVisible($pause);
        $this->assertNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        $this->assertEquals($device, DB::table('crypto_wallet_devices')->sole());
        $this->assertDatabaseHas('crypto_wallet_access_logs', [
            'operation' => 'resume-channel', 'actor_id' => $owner->id, 'device_id' => $device->id,
        ]);

        $access->pauseChannel($this->super, $method, $this->code($this->super));
        $access->revokeChannel($this->super, $method, $this->code($this->super));
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertActionHidden($resume)->assertActionVisible($pair)
            ->mountAction($devices)->assertMountedActionModalSee(__('wallet_access_ui.device.revoked'))
            ->assertMountedActionModalDontSee(__('wallet_access_ui.device.no_expiry'));
        $this->assertDatabaseMissing('crypto_wallet_devices', ['revoked_at' => null]);
    }

    public function test_pausing_before_pairing_cancels_the_code_and_only_the_owner_can_reauthorize(): void
    {
        $owner = $this->operator();
        $owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::wallet());
        $method = $this->importWallet($owner, 'system');
        $method->update(['is_active' => true]);
        $access = app(CryptoWalletAccessService::class);
        $access->pairChannel($owner, $method, $this->code($owner), true);
        $old = DB::table('crypto_wallet_devices')->sole();
        $pause = TestAction::make('pauseWalletChannel')->table($method);
        $pair = TestAction::make('pairWalletChannel')->table($method);
        $revoke = TestAction::make('revokeWalletChannel')->table($method);
        $page = Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertActionHidden($pair)
            ->assertActionHidden(TestAction::make('replaceWalletDevice')->table($method))
            ->assertActionHidden(TestAction::make('walletDevices')->table($method))
            ->assertActionVisible($revoke)->mountAction($pause)
            ->setActionData(['mfa_code' => 'invalid'])->callMountedAction()->assertHasActionErrors(['mfa_code']);
        $this->assertNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        $page->setActionData(['mfa_code' => $this->code($this->super)])->callMountedAction()->assertHasNoActionErrors()
            ->assertSee(__('crypto.wallet_checkout.channel_paused'));
        $this->assertTrue($method->fresh()->is_active);
        $this->assertNotNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'pause-channel', 'actor_id' => $this->super->id, 'item_count' => 1]);
        $this->assertDatabaseHas('crypto_wallet_devices', ['id' => $old->id, 'code_hash' => null]);
        try {
            $access->pairChannel($this->super, $method, $this->code($this->super), true);
            $this->fail('An emergency operator cannot authorize on behalf of the owner.');
        } catch (AuthorizationException) {
            $this->assertNotNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        }
        try {
            $access->pairChannel($owner, $method, $this->code($owner), false);
            $this->fail('Reauthorization requires fresh consent.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('include_future_merchants', $exception->errors());
        }

        $this->actingAs($owner);
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertActionHidden(TestAction::make('resumeWalletChannel')->table($method))->callAction($pair, data: [
            'include_future_merchants' => true, 'mfa_code' => $this->code($owner),
        ])->assertHasNoActionErrors()->assertDispatched('wallet-pairing-issued');
        $this->assertNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'resume-channel', 'actor_id' => $owner->id]);
        $this->assertNotNull(DB::table('crypto_wallet_devices')->where('id', $old->id)->sole()->revoked_at);
        $this->actingAs($this->super);
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->callAction($revoke, data: ['mfa_code' => $this->code($this->super)])
            ->assertHasNoActionErrors()->assertSee(__('crypto.wallet_checkout.channel_unpaired'));
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'revoke-channel', 'actor_id' => $this->super->id, 'item_count' => 1]);
        $this->assertDatabaseMissing('crypto_wallet_devices', ['revoked_at' => null]);
    }

    public function test_removing_the_network_permission_permanently_revokes_channel_codes_but_retains_read_only_access(): void
    {
        $owner = $this->operator();
        $owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::wallet());
        $method = $this->importWallet($owner, 'system');
        $method->update(['is_active' => true]);
        $this->merchant->update(['owner_id' => $owner->id]);
        $method->assignedMerchants()->attach($this->merchant);
        $access = app(CryptoWalletAccessService::class);
        $access->pairChannel($owner, $method, $this->code($owner), true);
        $access->pair($owner, $method, $this->merchant->id, $this->code($owner));
        $roles = app(PlatformRoleProvisioningService::class);
        $roles->syncWalletPermissions($this->super, $owner, [
            'permissions' => array_values(array_diff(Permissions::wallet(), [Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK])),
            'mfa_code' => $this->code($this->super),
        ]);
        $this->actingAs($owner->fresh());
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')->assertActionHidden(TestAction::make('pairWalletChannel')->table($method))
            ->assertActionVisible(TestAction::make('pairWallet')->table($method));
        $roles->syncWalletPermissions($this->super, $owner, [
            'permissions' => Permissions::wallet(), 'mfa_code' => $this->code($this->super),
        ]);
        $this->assertDatabaseHas('crypto_wallet_devices', ['merchant_id' => $this->merchant->id, 'revoked_at' => null]);
        $this->assertDatabaseMissing('crypto_wallet_devices', ['merchant_id' => null, 'revoked_at' => null]);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'invalidated', 'actor_id' => $owner->id, 'merchant_id' => null]);
    }

    #[TestWith(['pair'])]
    #[TestWith(['replace'])]
    #[TestWith(['devices'])]
    #[TestWith(['pause'])]
    #[TestWith(['resume'])]
    #[TestWith(['revoke'])]
    public function test_another_manager_with_all_wallet_permissions_cannot_control_the_channel(string $operation): void
    {
        $method = $this->importWallet($this->super, 'system');
        $method->update(['is_active' => true]);
        $other = $this->operator();
        $other->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::wallet());
        $this->actingAs($other);
        $access = app(CryptoWalletAccessService::class);
        $this->expectException(AuthorizationException::class);
        match ($operation) {
            'pair' => $access->pairChannel($other, $method, $this->code($other), true),
            'replace' => $access->pairChannel($other, $method, $this->code($other), true, true, true),
            'devices' => $access->channelDevices($other, $method),
            'pause' => $access->pauseChannel($other, $method, $this->code($other)),
            'resume' => $access->resumeChannel($other, $method, $this->code($other)),
            'revoke' => $access->revokeChannel($other, $method, $this->code($other)),
        };
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_agent_and_other_merchants_cannot_grant_or_manage_the_merchants_own_sweeps(bool $agent): void
    {
        $method = $this->importWallet($this->super, $this->merchant->id);
        $method->update(['is_active' => true]);
        $operator = $this->operator($agent ? null : Merchant::query()->create(['name' => 'Another merchant', 'status' => true])->id);
        if ($agent) {
            $this->merchant->update(['owner_id' => $operator->id]);
        }
        $operator->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::wallet());
        $this->actingAs($operator);
        $access = app(CryptoWalletAccessService::class);
        $this->assertFalse($access->canViewDevices($operator, $method));
        $this->assertFalse($access->canStopChannel($operator, $method));
        $this->assertFalse($access->canRevoke($operator, $method));
        $this->expectException(AuthorizationException::class);
        $access->pairChannel($operator, $method, $this->code($operator), true, allowAutomatic: true);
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
        Livewire::test(ListPaymentMethods::class)->set('activeTab', 'crypto')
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
    #[TestWith([Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK])]
    public function test_removing_required_role_permissions_revokes_devices_unless_other_grants_remain(string $permission): void
    {
        $roles = app(MerchantRoleProvisioningService::class);
        $templates = array_map(fn (array $definition): array => $definition['permissions'], $roles->definitions());
        $templates['payment_channel_admin'][] = Permissions::CRYPTO_WALLET_PAIR;
        $templates['payment_channel_admin'][] = Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK;
        $roles->saveAndSync($templates);
        $role = Role::query()->where('merchant_id', $this->merchant->id)
            ->where('name', MerchantRoleProvisioningService::PAYMENT_CHANNEL_ADMIN_LABEL)->sole();
        $method = $this->importWallet($this->super, $this->merchant->id);
        $method->update(['is_active' => true]);
        $actor = $this->operator($this->merchant->id);
        $other = $this->operator($this->merchant->id);
        $other->givePermissionTo($permission);
        foreach ([$actor, $other] as $operator) {
            $operator->assignRole($role);
            if ($permission === Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK) {
                app(CryptoWalletAccessService::class)->pairChannel($operator, $method, $this->code($operator), true);
            } else {
                app(CryptoWalletAccessService::class)->pair($operator, $method, $this->merchant->id, $this->code($operator));
            }
        }

        $original = $templates;
        $templates['payment_channel_admin'] = array_values(array_diff($templates['payment_channel_admin'], [$permission]));
        $roles->saveAndSync($templates);
        $roles->saveAndSync($original);
        $this->assertNotNull(DB::table('crypto_wallet_devices')->where('actor_id', $actor->id)->sole()->revoked_at);
        $this->assertNull(DB::table('crypto_wallet_devices')->where('actor_id', $other->id)->sole()->revoked_at);
    }

    public function test_reprovisioning_merchant_roles_revokes_only_the_lost_network_grant_before_permissions_return(): void
    {
        $method = $this->importWallet($this->super, $this->merchant->id);
        $method->update(['is_active' => true]);
        $actor = $this->operator($this->merchant->id);
        $actor->givePermissionTo(Permissions::CRYPTO_WALLET_PAIR, Permissions::PAYMENT_METHODS_MANAGE);
        $role = Role::query()->where('merchant_id', $this->merchant->id)
            ->where('name', MerchantRoleProvisioningService::PAYMENT_CHANNEL_ADMIN_LABEL)->sole();
        $role->givePermissionTo(Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK);
        $actor->assignRole($role);
        $access = app(CryptoWalletAccessService::class);
        $grant = $access->pairChannel($actor, $method, $this->code($actor), true, allowAutomatic: true);
        $this->activateChannelDevice(json_decode($grant, true, flags: JSON_THROW_ON_ERROR)['code']);
        $access->pair($actor, $method, $this->merchant->id, $this->code($actor));

        $this->artisan('merchants:provision-roles', ['merchant_id' => $this->merchant->id])->assertSuccessful();
        $role->givePermissionTo(Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK);

        $this->assertDatabaseHas('crypto_wallet_devices', ['sweep_mode' => 'automatic', 'token_hash' => null]);
        $this->assertNotNull(DB::table('crypto_wallet_devices')->where('sweep_mode', 'automatic')->sole()->revoked_at);
        $this->assertDatabaseHas('crypto_wallet_devices', ['sweep_mode' => null, 'revoked_at' => null]);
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

    private function activateChannelDevice(string $code): void
    {
        $key = sodium_crypto_sign_keypair();
        $origin = config('app.url');
        $path = '/wallet/v1/pair';
        $body = json_encode(['code' => $code, 'public_key' => base64_encode(sodium_crypto_sign_publickey($key))],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $time = (string) now()->timestamp;
        $nonce = bin2hex(random_bytes(16));
        $message = implode("\n", ['POST', $origin, $path, $time, $nonce, hash('sha256', $body), hash('sha256', '')]);
        $this->call('POST', $origin.$path, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WALLET_TIME' => $time, 'HTTP_X_WALLET_NONCE' => $nonce,
            'HTTP_X_WALLET_SIGNATURE' => base64_encode(sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($key))),
        ], $body)->assertOk()->assertJsonPath('expires_at', null);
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

    private function importWallet(User $actor, int|string $merchantId, string $tag = 'crypto_tron_usdt'): PaymentMethod
    {
        $imports = app(CryptoWalletImportService::class);
        $preview = $imports->preview($actor, file_get_contents(base_path('wallet/test/fixtures/mainnet.json')));
        $result = $imports->import($actor, $preview, [
            'merchant_id' => $merchantId, 'selected' => [$tag], 'mfa_code' => $this->code($actor), 'prefix' => 'Wallet',
        ]);

        return PaymentMethod::query()->findOrFail($result[0]['payment_method_id']);
    }
}
