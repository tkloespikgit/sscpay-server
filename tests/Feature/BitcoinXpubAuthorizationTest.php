<?php

namespace Tests\Feature;

use App\Exceptions\BalanceOperationException;
use App\Models\Merchant;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\BitcoinXpubAuthorizationService;
use App\Support\BitcoinXpubCheckout;
use App\Support\CryptoNetworkPolicy;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class BitcoinXpubAuthorizationTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesTestOrders;
    use RefreshDatabase;

    public function test_only_an_active_super_admin_with_a_fresh_code_can_grant_and_revoke_receipt_access(): void
    {
        $method = $this->unboundBitcoinMethod();
        $id = $this->merchant->id;
        $service = app(BitcoinXpubAuthorizationService::class);
        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        foreach ([['is_super_admin' => false], ['merchant_id' => $id], ['status' => false]] as $change) {
            $actor = User::factory()->create($change + ['is_super_admin' => true, 'status' => true]);
            try {
                $service->setEnabled($actor, $method, $id, true, '000000');
                $this->fail('Unexpected actor');
            } catch (AuthorizationException) {
                $this->assertDatabaseCount('crypto_btc_xpub_authorizations', 0);
            }
        }
        try {
            $service->setEnabled($admin, $method, $id, true, '000000');
            $this->fail('Expected step up');
        } catch (BalanceOperationException) {
            $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        }
        $admin->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $auth = $this->mock(AppAuthentication::class);
        $auth->shouldReceive('verifyCode')->with('123456', $admin->getAppAuthenticationSecret(), true)->times(4)->andReturn(true);
        $other = Merchant::create(['name' => 'Other', 'status' => true]);
        try {
            $service->setEnabled($admin, $method, $other->id, true, '123456');
            $this->fail('Unexpected merchant');
        } catch (ValidationException) {
            $this->assertDatabaseCount('crypto_btc_xpub_authorizations', 0);
        }
        $service->setEnabled($admin, $method, $id, true, '123456');
        $service->setEnabled($admin, $method, $id, true, '123456');
        $this->assertSame([$id], BitcoinXpubCheckout::authorizedMerchantIds($method->id));
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        $this->assertFalse(CryptoNetworkPolicy::allowsSweep('bitcoin-mainnet', 'BTC', false));
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
        $method->update(['is_active' => false]);
        $service->setEnabled($admin, $method, $id, false, '123456');
        $method->update(['is_active' => true]);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $this->assertDatabaseHas('crypto_btc_xpub_authorizations', ['granted_by' => $admin->id, 'revoked_by' => $admin->id]);
    }

    public function test_upgrade_retains_only_valid_grants_and_existing_merchant_asset_restrictions(): void
    {
        $method = $this->unboundBitcoinMethod();
        $scope = BitcoinXpubCheckout::scope($this->merchant->id, $method->id);
        config(['crypto-mainnet.btc_xpub_scopes' => ['stale', $scope, $scope], 'crypto-mainnet.checkout' => ['eth']]);
        $migration = require database_path('migrations/2026_12_22_234342_create_crypto_btc_xpub_authorizations_table.php');
        DB::table('system_configs')->where('config_key', 'like', 'crypto.mainnet_merchant_checkout.%')->delete();
        $migration->up();
        $this->assertDatabaseCount('crypto_btc_xpub_authorizations', 1);
        $this->assertSame('false', SystemConfig::get('crypto.mainnet_merchant_checkout.btc'));
        $this->assertSame('true', SystemConfig::get('crypto.mainnet_merchant_checkout.eth'));
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($method));
        DB::table('crypto_btc_xpub_authorizations')->update(['revoked_at' => now()]);
        SystemConfig::set('crypto.mainnet_merchant_checkout.btc', true);
        $migration->up();
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($method));
        $this->assertSame('true', SystemConfig::get('crypto.mainnet_merchant_checkout.btc'));
    }
}
