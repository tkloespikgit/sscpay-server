<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentMethodResource\Pages\EditPaymentMethod;
use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\CryptoAddressAllocationService;
use App\Services\CryptoWalletImportService;
use App\Services\PaymentMethodOwnershipService;
use App\Support\CryptoNetworkPolicy;
use App\Support\Permissions;
use Database\Factories\CryptoPublicAccountFactory;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesTestOrders;
use Tests\Feature\CryptoAddressAllocationTest;
use Tests\TestCase;

class CryptoWalletImportTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesTestOrders;
    use LazilyRefreshDatabase;

    private User $actor;

    private CryptoWalletImportService $imports;

    private string $json;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $clock = \Mockery::mock(Google2FA::class)->makePartial();
        $clock->shouldReceive('getTimestamp')->andReturnUsing(fn (): int => intdiv(now()->getTimestamp(), 30));
        $this->app->instance(Google2FA::class, $clock);
        $this->actor = $this->operator(super: true);
        $this->actingAs($this->actor);
        Filament::setCurrentPanel('admin');
        $this->imports = app(CryptoWalletImportService::class);
        $this->json = file_get_contents(base_path('wallet/test/fixtures/mainnet.json'));
    }

    public function test_list_previews_the_wallet_export_and_imports_all_five_methods_once(): void
    {
        Http::preventStrayRequests();
        $entries = json_decode($this->json, true)['entries'];
        $page = Livewire::test(ListPaymentMethods::class)
            ->mountAction('importWallet')
            ->assertActionMounted('importWallet')
            ->call('previewWalletPackage', $this->json)
            ->assertActionDataSet(['selected' => array_column($entries, 'template_tag')]);
        $html = implode('', $page->instance()->getSchema('mountedActionSchema0')->getFlatFields()['selected']->getDescriptions());
        $this->assertStringContainsString($entries[0]['source_fingerprint'], $html);
        $this->assertStringContainsString($entries[4]['config']['recovery_address_1'], $html);
        $this->assertDatabaseCount('payment_methods', 0);

        $page->setActionData([
            'merchant_id' => $this->merchant->id, 'prefix' => 'Office',
            'fee_percent' => '1.2501', 'fee_fixed' => '0.33', 'max_amount_per_transaction' => '200.01',
            'mfa_code' => $this->code(),
        ])->callMountedAction()->assertHasNoActionErrors()->assertActionNotMounted('importWallet');

        $this->assertDatabaseCount('payment_methods', 5);
        $this->assertDatabaseCount('crypto_wallet_bindings', 5);
        foreach ($entries as $entry) {
            $method = PaymentMethod::query()->whereHas('configMap', fn ($q) => $q->where('payment_config_tag', $entry['template_tag']))->sole();
            $this->assertFalse($method->is_active);
            $this->assertSame($this->merchant->id, $method->merchant_id);
            $this->assertSame('1.2501', $method->fee_percent);
            $this->assertSame('0.33', $method->fee_fixed);
            $this->assertSame('200.01', $method->max_amount_per_transaction);
            $this->assertEquals($entry['config'], $method->config);
            $this->assertDatabaseHas('crypto_wallet_bindings', [
                'payment_method_id' => $method->id, 'source_fingerprint' => $entry['source_fingerprint'],
                'created_by' => $this->actor->id, 'binding_version' => 1,
            ]);
        }
        $this->assertDatabaseCount('merchant_payment_methods', 0);
        $this->assertDatabaseCount('crypto_public_accounts', 0);

        $method = PaymentMethod::query()->oldest('id')->firstOrFail();
        Livewire::test(EditPaymentMethod::class, ['record' => $method->id])
            ->fillForm(['method_name' => 'Updated', 'fee_percent' => '1.01', 'is_active' => true])
            ->call('save')->assertHasNoFormErrors();
        $method->refresh();
        $this->assertTrue($method->is_active);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $this->configureMainnetReceipts();
        $order = $this->makeOrder('first', 'first', ['payment_method_id' => $method->id, 'payment_type' => 'crypto']);
        $allocation = app(CryptoAddressAllocationService::class)->allocate($this->merchant->id, $order->id, $method->id, 'wallet-first-allocation');
        $this->assertSame(2, $allocation->derivation_index);

        $preview = $this->preview();
        $results = $this->imports->import($this->actor, $preview, $this->importData(array_keys($preview['templates'])));
        $this->assertSame(array_fill(0, 5, 'existing'), array_column($results, 'status'));
        $this->assertSame(PaymentMethod::query()->orderBy('id')->pluck('id')->all(), array_column($results, 'payment_method_id'));
        $this->assertSame('Updated', $method->refresh()->method_name);
        $this->assertSame('1.0100', $method->fee_percent);
        $this->assertTrue($method->is_active);
        $this->assertSame($allocation->getAttributes(), $allocation->fresh()->getAttributes());
        $this->assertDatabaseCount('crypto_wallet_imports', 2);
        $audit = DB::table('crypto_wallet_imports')->latest('id')->first();
        $this->assertSame('completed', $audit->result);
        $this->assertEquals($results, json_decode($audit->entries, true));
        $this->assertStringNotContainsString('xpub', $audit->entries);
        Http::assertNothingSent();
    }

    public function test_merchant_import_accepts_all_five_enabled_assets_only_for_its_owner_without_approval(): void
    {
        Http::preventStrayRequests();
        $other = Merchant::create(['name' => 'Other merchant', 'status' => true]);
        $this->actor = $this->operator($this->merchant->id);
        $this->actor->givePermissionTo([Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT]);
        $this->actingAs($this->actor);
        $preview = $this->preview();
        $this->imports->import($this->actor, $preview, $this->importData(array_keys($preview['templates'])));
        $this->configureMainnetReceipts();

        $methods = PaymentMethod::query()->forMerchant($this->merchant->id)->get();
        $this->assertCount(5, $methods);
        $this->assertCount(0, CryptoNetworkPolicy::eligible($methods, $this->merchant->id));
        foreach ($methods as $method) {
            $method->update(['is_active' => true]);
        }

        $this->assertCount(5, CryptoNetworkPolicy::eligible($methods, $this->merchant->id));
        $this->assertCount(0, CryptoNetworkPolicy::eligible($methods, $other->id));
        $this->assertDatabaseCount('crypto_wallet_imports', 1);
        $this->assertDatabaseCount('crypto_wallet_bindings', 5);
        Http::assertNothingSent();
    }

    public function test_new_platform_wallet_receives_all_five_assets_by_assignment_without_deployment_settings(): void
    {
        Http::preventStrayRequests();
        $preview = $this->preview();
        $this->imports->import($this->actor, $preview, ['merchant_id' => 'system'] + $this->importData(array_keys($preview['templates'])));
        $this->configureMainnetReceipts();
        $methods = PaymentMethod::query()->get();
        $this->assertCount(5, $methods);

        foreach ($methods as $method) {
            $this->assertFalse($method->is_active);
            $method->update(['is_active' => true]);
        }
        $this->assertCount(0, CryptoNetworkPolicy::eligible($methods, $this->merchant->id));
        foreach ($methods as $method) {
            Livewire::test(EditPaymentMethod::class, ['record' => $method->id])
                ->call('setMerchantAuthorization', $this->merchant->id, true);
        }

        $this->assertCount(5, CryptoNetworkPolicy::eligible($methods, $this->merchant->id));
        config(['crypto-mainnet.checkout' => ['eth']]);
        $this->assertCount(5, CryptoNetworkPolicy::eligible($methods, $this->merchant->id));
        Http::assertNothingSent();
    }

    public function test_platform_wallet_displays_independent_receipt_and_sweep_status_for_the_selected_merchant(): void
    {
        Http::preventStrayRequests();
        $this->imports->import($this->actor, $this->preview(), ['merchant_id' => 'system'] + $this->importData(['crypto_bitcoin_btc']));
        $method = PaymentMethod::query()->sole();
        $method->assignedMerchants()->attach($this->merchant);
        $method->update(['is_active' => true]);
        $this->configureMainnetReceipts();

        $page = Livewire::test(ListPaymentMethods::class)->assertSee(__('crypto.wallet_checkout.managed'))
            ->toggleAllTableColumns(false)
            ->filterTable('merchant_id', $this->merchant->id)
            ->assertSee(__('crypto.wallet_checkout.ready'))->assertSee(__('crypto.wallet_checkout.sweep_off'));
        $this->setCryptoSettings(['crypto.mainnet_sweep_enabled' => true, 'crypto.mainnet_sweep.btc' => true]);
        $page->call('$refresh')->assertSee(__('crypto.wallet_checkout.sweep_pending'));
        $this->mockPlatformWalletRelease('0.9.4');
        $page->call('$refresh')->assertSee(__('crypto.wallet_checkout.ready'))->assertSee(__('crypto.wallet_checkout.sweep_pending'));
        $this->mockPlatformWalletRelease();
        $page->call('$refresh')->assertSee(__('crypto.wallet_checkout.sweep_approved'))
            ->assertSee(__('crypto.wallet_checkout.channel_unpaired'));
        $other = Merchant::create(['name' => 'Second merchant', 'status' => true]);
        $method->assignedMerchants()->attach($other);
        $page->filterTable('merchant_id', null)
            ->assertSee(__('crypto.wallet_checkout.sweep_approved'))
            ->filterTable('merchant_id', $other->id)
            ->assertSee(__('crypto.wallet_checkout.ready'))->assertSee(__('crypto.wallet_checkout.sweep_approved'))
            ->assertSee(__('crypto.wallet_checkout.channel_unpaired'));
        Http::assertNothingSent();
    }

    public function test_deployed_preflight_checks_platform_and_merchant_wallets_without_sweep_approval(): void
    {
        Http::preventStrayRequests();
        $this->imports->import($this->actor, $this->preview(), ['merchant_id' => 'system'] + $this->importData(['crypto_bitcoin_btc']));
        $shared = PaymentMethod::query()->sole();
        $shared->update(['is_active' => true]);
        $shared->assignedMerchants()->attach($this->merchant->id);
        $this->configureMainnetReceipts();

        $addresses = CryptoAddressAllocationTest::mainnetTemplates()['BTC'][2];
        $own = $shared->replicate(['method_code_uniq']);
        $own->fill(['merchant_id' => $this->merchant->id, 'method_code' => 'own_btc', 'config' => [
            'extended_public_key' => CryptoPublicAccountFactory::EXAMPLE_XPUB,
            'recovery_address_0' => $addresses[0], 'recovery_address_1' => $addresses[1],
        ] + $shared->config])->save();
        $this->enableMainnet($own);

        config(['crypto-mainnet.approvals' => []]);
        $this->artisan('wallet:preflight --deployed')->expectsOutputToContain('商户自有钱包仅收款 · 配置核对通过')
            ->expectsOutputToContain('平台钱包后台收款 · 配置核对通过')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_preview_rejects_an_invalid_package_without_storing_or_echoing_its_contents(): void
    {
        $bad = str_replace('"package_version"', '"seed":"PRIVATE_MARKER","package_version"', $this->json);
        Livewire::test(ListPaymentMethods::class)->mountAction('importWallet')
            ->call('previewWalletPackage', $bad)->assertReturned(__('wallet_package.format'))
            ->assertSet('walletPreview', null)->assertDontSee('PRIVATE_MARKER');
        $this->assertDatabaseCount('payment_methods', 0);
        $audit = DB::table('crypto_wallet_imports')->where('result', 'invalid_package')->sole();
        $this->assertSame([], json_decode($audit->entries, true));
    }

    public function test_template_is_rechecked_even_for_an_unselected_entry_after_preview(): void
    {
        $page = Livewire::test(ListPaymentMethods::class)->mountAction('importWallet')
            ->call('previewWalletPackage', $this->json);
        PaymentMethodConfigMap::query()->where('payment_config_tag', 'crypto_tron_usdt')->update(['is_active' => false]);
        $page->setActionData($this->importData(['crypto_bitcoin_btc']))->callMountedAction()
            ->assertHasActionErrors(['package']);
        $this->assertDatabaseCount('crypto_wallet_bindings', 0);
        $this->assertDatabaseCount('payment_methods', 0);
    }

    public function test_selective_system_import_rejects_totp_replay_and_a_copy_has_no_source_binding(): void
    {
        $preview = $this->preview();
        $data = ['merchant_id' => 'system'] + $this->importData(['crypto_tron_usdt']);
        $this->imports->import($this->actor, $preview, $data);
        $method = PaymentMethod::query()->sole();
        $this->assertNull($method->merchant_id);
        $this->assertSame($this->actor->id, $method->owner_id);
        $this->assertTrue($method->hasWalletBinding());
        $this->assertSame('tron-mainnet', $method->config['network']);
        $this->assertDatabaseCount('merchant_payment_methods', 0);

        Livewire::test(ListPaymentMethods::class)->mountAction('importWallet')
            ->call('previewWalletPackage', $this->json)
            ->setActionData(['selected' => ['crypto_bitcoin_btc']] + $data)
            ->callMountedAction()->assertHasActionErrors(['mfa_code']);
        $this->assertDatabaseHas('crypto_wallet_imports', ['actor_id' => $this->actor->id, 'result' => 'mfa_failed']);
        $this->assertDatabaseCount('payment_methods', 1);

        Livewire::test(ListPaymentMethods::class)
            ->callAction(TestAction::make('duplicate')->table($method))->assertHasNoActionErrors();
        $copy = PaymentMethod::query()->whereKeyNot($method->id)->sole();
        $this->assertFalse($copy->is_active);
        $this->assertFalse($copy->hasWalletBinding());
        $this->assertDatabaseCount('crypto_wallet_bindings', 1);
    }

    public function test_import_requires_both_permissions_and_rechecks_them_on_submission(): void
    {
        $this->actor = $this->operator();
        $this->actingAs($this->actor);
        $this->actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        Livewire::test(ListPaymentMethods::class)->assertActionHidden('importWallet');
        $this->actor->givePermissionTo(Permissions::CRYPTO_WALLET_IMPORT);
        $preview = $this->preview();

        foreach ([Permissions::CRYPTO_WALLET_IMPORT, Permissions::PAYMENT_METHODS_MANAGE] as $permission) {
            $this->actor->fresh()->revokePermissionTo($permission);
            try {
                $this->imports->import($this->actor, $preview, ['merchant_id' => 'system'] + $this->importData(['crypto_litecoin_ltc']));
                $this->fail('Revoked import was accepted.');
            } catch (AuthorizationException) {
                $this->assertDatabaseCount('payment_methods', 0);
            }
            $this->actor->fresh()->givePermissionTo($permission);
        }
        $this->assertSame(2, DB::table('crypto_wallet_imports')->where('result', 'forbidden')->count());
    }

    public function test_merchant_cannot_choose_another_scope_or_supply_platform_settings(): void
    {
        $foreign = Merchant::create(['name' => 'Other merchant', 'status' => true]);
        $this->actor = $this->operator($this->merchant->id);
        $this->actor->givePermissionTo([Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT]);
        $this->actingAs($this->actor);
        $preview = $this->preview();
        foreach (['system', $foreign->id] as $target) {
            try {
                $this->imports->import($this->actor, $preview, ['merchant_id' => $target] + $this->importData(['crypto_litecoin_ltc']));
                $this->fail('Cross-tenant import was accepted.');
            } catch (AuthorizationException) {
                $this->assertDatabaseCount('payment_methods', 0);
            }
        }

        $this->imports->import($this->actor, $preview, $this->importData(['crypto_bitcoin_btc']) + [
            'fee_percent' => '80', 'fee_fixed' => '20', 'owner_id' => 111, 'is_active' => true, 'assignedMerchants' => [111],
        ]);
        $method = PaymentMethod::query()->sole();
        $this->assertSame('0.0000', $method->fee_percent);
        $this->assertSame('0.00', $method->fee_fixed);
        $this->assertNull($method->owner_id);
        $this->assertSame($this->merchant->id, $method->merchant_id);
        $this->assertFalse($method->is_active);
    }

    public function test_cancel_discards_public_preview_and_reopening_requires_a_new_file(): void
    {
        Livewire::test(ListPaymentMethods::class)->mountAction('importWallet')
            ->call('previewWalletPackage', $this->json)
            ->assertSet('walletPreview.json', $this->json)
            ->unmountAction()->assertSet('walletPreview', null)
            ->mountAction('importWallet')->assertSet('walletPreview', null);
    }

    public function test_a_mainnet_package_cannot_be_split_between_custodians_even_using_different_assets(): void
    {
        $this->assertTrue(Schema::hasIndex('crypto_wallet_bindings', ['source_fingerprint']));
        $this->assertFalse(Schema::hasIndex('crypto_wallet_bindings', ['source_fingerprint'], 'unique'));
        $this->assertTrue(Schema::hasIndex('crypto_wallet_bindings', 'wallet_binding_source_unique', 'unique'));
        $this->imports->import($this->actor, $this->preview(), $this->importData(['crypto_ethereum_eth']));
        $this->actor = $this->operator();
        $this->actor->givePermissionTo([Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT]);
        $own = Merchant::create(['name' => 'Managed merchant', 'owner_id' => $this->actor->id, 'status' => true]);
        $this->actingAs($this->actor);
        $preview = $this->preview();
        foreach ([$own->id, 'system'] as $target) {
            foreach (['crypto_ethereum_eth', 'crypto_tron_usdt'] as $tag) {
                try {
                    $this->imports->import($this->actor, $preview, ['merchant_id' => $target] + $this->importData([$tag]));
                    $this->fail('Mainnet wallet was reused by a different custodian.');
                } catch (ValidationException $exception) {
                    $this->assertSame([__('wallet_import.unavailable', ['tag' => $tag])], $exception->errors()['selected']);
                }
            }
        }
        $this->assertDatabaseCount('crypto_wallet_bindings', 1);
        $this->assertDatabaseCount('payment_methods', 1);
        $this->assertSame(4, DB::table('crypto_wallet_imports')->where('result', 'rejected')->count());
    }

    public function test_manager_can_only_import_for_currently_owned_merchants(): void
    {
        $tag = 'crypto_ethereum_eth';
        $this->actor = $this->operator();
        $this->actor->givePermissionTo([Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT]);
        $own = Merchant::create(['name' => 'Managed merchant', 'owner_id' => $this->actor->id, 'status' => true]);
        $this->actingAs($this->actor);
        $preview = $this->preview();
        $data = ['merchant_id' => $own->id] + $this->importData([$tag]);
        $created = $this->imports->import($this->actor, $preview, $data);
        $this->assertSame('created', $created[0]['status']);
        $this->assertSame($own->id, PaymentMethod::query()->sole()->merchant_id);
        $this->assertDatabaseCount('crypto_wallet_bindings', 1);

        $own->update(['owner_id' => null]);
        $this->expectException(AuthorizationException::class);
        $this->imports->import($this->actor, $preview, ['merchant_id' => $own->id] + $this->importData([$tag]));
    }

    public function test_bound_source_cannot_be_transferred_and_deleted_binding_rolls_back_earlier_rows(): void
    {
        $preview = $this->preview();
        $this->imports->import($this->actor, $preview, ['merchant_id' => 'system'] + $this->importData(['crypto_tron_usdt']));
        $original = PaymentMethod::query()->sole();
        $newOwner = $this->operator();
        try {
            app(PaymentMethodOwnershipService::class)->changeOwner($original, $this->actor, $newOwner->id);
            $this->fail('A bound payment method was transferred.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('owner_id', $exception->errors());
        }
        $this->assertSame($this->actor->id, $original->refresh()->owner_id);
        $original->delete();

        try {
            $this->imports->import($this->actor, $preview, ['merchant_id' => 'system'] + $this->importData(array_keys($preview['templates'])));
            $this->fail('Import overwrote a deleted binding.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('wallet_import.unavailable', ['tag' => 'crypto_tron_usdt'])], $exception->errors()['selected']);
        }

        $this->assertDatabaseCount('payment_methods', 1);
        $this->assertSoftDeleted($original);
        $this->assertDatabaseCount('crypto_wallet_bindings', 1);
        $this->assertDatabaseHas('crypto_wallet_bindings', ['ownership_scope' => 'user:'.$this->actor->id, 'payment_method_id' => $original->id]);
        $this->assertDatabaseHas('crypto_wallet_imports', ['result' => 'rejected', 'actor_id' => $this->actor->id]);
    }

    public function test_changing_a_test_token_contract_on_a_previously_bound_source_is_a_conflict(): void
    {
        $this->json = file_get_contents(base_path('wallet/test/fixtures/testnet.json'));
        $contracts = [
            'crypto.test_tokens.ethereum-sepolia' => '0x'.str_repeat('c', 40),
            'crypto.test_tokens.tron-shasta' => 'TWCL826n2tBuoR7mp6oj5FzgitmfWSwCGZ',
        ];
        $this->setCryptoSettings($contracts);
        $this->imports->import($this->actor, $this->preview(), $this->importData(['crypto_ethereum_usdt']));
        $old = PaymentMethod::query()->sole();
        $upper = str_replace($contracts['crypto.test_tokens.ethereum-sepolia'], '0x'.str_repeat('C', 40), $this->json);
        $repeat = $this->imports->import($this->actor, $this->imports->preview($this->actor, $upper), $this->importData(['crypto_ethereum_usdt']));
        $this->assertSame('existing', $repeat[0]['status']);
        $newContract = '0x'.str_repeat('b', 40);
        $this->setCryptoSettings(['crypto.test_tokens.ethereum-sepolia' => $newContract]);
        $this->json = str_replace($contracts['crypto.test_tokens.ethereum-sepolia'], $newContract, $this->json);

        try {
            $this->imports->import($this->actor, $this->preview(), $this->importData(['crypto_bitcoin_btc', 'crypto_ethereum_usdt']));
            $this->fail('Import overwrote a bound contract.');
        } catch (ValidationException $exception) {
            $this->assertSame([__('wallet_import.changed', [
                'tag' => 'crypto_ethereum_usdt', 'field' => __('crypto.config.contract_address'),
            ])], $exception->errors()['selected']);
        }
        $this->assertDatabaseCount('payment_methods', 1);
        $this->assertSame($contracts['crypto.test_tokens.ethereum-sepolia'], $old->refresh()->config['contract_address']);

        $this->expectException(ValidationException::class);
        $old->update(['config' => ['contract_address' => $newContract] + $old->config]);
    }

    private function configureMainnetReceipts(): void
    {
        $this->setCryptoSettings([
            'app.url' => 'https://pay.example.test', 'wallet-release.channel' => 'main', 'services.wallet_build.branch' => 'main',
            'crypto-mainnet.checkout' => [], 'crypto-mainnet.sweep' => [], 'crypto-mainnet.automatic' => [],
            'crypto-mainnet.approvals' => [], 'crypto-mainnet.btc_xpub_scopes' => [],
            'crypto.checkout_enabled' => true, 'crypto.subscriptions_enabled' => true,
            'crypto.history_enabled' => true, 'crypto.verification_enabled' => true, 'crypto.settlement_enabled' => true,
            'crypto.webhook_base_url' => 'https://hook.example.test', 'crypto.history_max_head_age_seconds' => '3600',
            'crypto.api_key' => 'local-test-only', 'crypto.mainnet_hmac_secret' => 'fake-mainnet-local-testing-only',
            'crypto.mainnet_checkout_enabled' => true, 'crypto.mainnet_checkout.btc' => true,
            'crypto.mainnet_checkout.ltc' => true, 'crypto.mainnet_checkout.eth' => true,
            'crypto.mainnet_checkout.usdt_erc20' => true, 'crypto.mainnet_checkout.usdt_trc20' => true,
            'crypto.utxo_min_confirmations.bitcoin-mainnet' => '6', 'crypto.utxo_min_confirmations.litecoin-mainnet' => '12',
            'crypto.evm_min_confirmations.ethereum-mainnet' => '12', 'crypto.tron_min_confirmations.tron-mainnet' => '20',
        ]);
        foreach (CryptoNetworkPolicy::GENESIS as $network => $genesis) {
            SystemConfig::set('crypto.genesis_hashes.'.$network, $genesis);
        }
    }

    private function operator(?int $merchantId = null, bool $super = false): User
    {
        $user = User::factory()->create(['is_super_admin' => $super, 'status' => true, 'merchant_id' => $merchantId]);
        $user->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());

        return $user;
    }

    private function code(): string
    {
        $this->travel(31)->seconds();

        return app(AppAuthentication::class)->getCurrentCode($this->actor, $this->actor->getAppAuthenticationSecret());
    }

    /** @return array{json:string,templates:array<string,int>} */
    private function preview(): array
    {
        return $this->imports->preview($this->actor, $this->json);
    }

    /** @param list<string> $tags
     * @return array<string,mixed>
     */
    private function importData(array $tags): array
    {
        return ['merchant_id' => $this->merchant->id, 'selected' => $tags, 'mfa_code' => $this->code(), 'prefix' => 'Wallet'];
    }
}
