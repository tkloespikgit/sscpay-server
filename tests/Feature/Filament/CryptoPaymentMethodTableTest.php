<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\PaymentMethodResource\Pages\ListPaymentMethods;
use App\Models\Merchant;
use App\Models\User;
use App\Support\Permissions;
use Filament\Actions\Testing\TestAction;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class CryptoPaymentMethodTableTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesTestOrders;
    use LazilyRefreshDatabase;

    public function test_agent_view_does_not_issue_more_queries_for_each_additional_wallet_in_the_same_network(): void
    {
        $method = $this->unboundBitcoinMethod();
        $agent = User::factory()->create(['is_super_admin' => false, 'status' => true]);
        $agent->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $this->merchant->update(['owner_id' => $agent->id]);
        Filament::setCurrentPanel('admin');
        $page = Livewire::actingAs($agent)->test(ListPaymentMethods::class)->set('activeTab', 'crypto');

        DB::enableQueryLog();
        $page->call('$refresh');
        $single = count(DB::getQueryLog());
        foreach (['clone1', 'clone2'] as $code) {
            $method->replicate(['method_code_uniq'])->fill(['method_code' => $code])->save();
        }
        DB::flushQueryLog();
        $page->call('$refresh');
        $multiple = count(DB::getQueryLog());
        DB::disableQueryLog();

        $page->assertCountTableRecords(3);
        $this->assertSame($single, $multiple);
    }

    public function test_super_admin_grants_and_revokes_manual_bitcoin_checkout_for_an_assigned_merchant(): void
    {
        $method = $this->unboundBitcoinMethod();
        $super = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        $super->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $auth = $this->mock(AppAuthentication::class);
        $auth->shouldReceive('verifyCode')->with('000000', $super->getAppAuthenticationSecret(), true)->once()->andReturn(false);
        $auth->shouldReceive('verifyCode')->with('123456', $super->getAppAuthenticationSecret(), true)->twice()->andReturn(true);
        $method->forceFill(['merchant_id' => null, 'owner_id' => $super->id])->save();
        $other = Merchant::create(['name' => 'Secondary', 'status' => true]);
        $method->assignedMerchants()->attach([$this->merchant->id, $other->id]);
        $action = TestAction::make('authorizeBitcoinXpub')->table($method);
        Filament::setCurrentPanel('admin');

        $page = Livewire::actingAs($super)->withQueryParams(['tab' => 'crypto'])->test(ListPaymentMethods::class)
            ->assertCanSeeTableRecords([$method])
            ->call('applyOrderHeaderFilter', 'ownership', 'merchant')->assertCountTableRecords(0)
            ->call('applyOrderHeaderFilter', 'ownership', 'platform')->assertCanSeeTableRecords([$method])
            ->filterTable('merchant_id', $this->merchant->id)
            ->assertSee(__('crypto.wallet_checkout.xpub_required'))
            ->assertDontSee($method->config['extended_public_key'])
            ->mountAction($action)
            ->assertActionDataSet(['merchant_id' => $this->merchant->id])
            ->assertMountedActionModalSee(__('crypto.xpub.unauthorized'))
            ->setActionData(['operation' => 'enable', 'mfa_code' => '000000'])
            ->callMountedAction()->assertHasActionErrors(['mfa_code']);
        $this->assertDatabaseCount('crypto_btc_xpub_authorizations', 0);

        $page->setActionData(['mfa_code' => '123456'])->callMountedAction()->assertHasNoActionErrors()
            ->assertNotified(__('crypto.xpub.enabled'))->assertSee(__('crypto.wallet_checkout.ready'))
            ->mountAction(TestAction::make('verifyWalletCheckout')->table($method))
            ->assertMountedActionModalSee(__('crypto.methods.verified', ['merchant' => $this->merchant->name, 'code' => $method->method_code]))
            ->call('unmountAction')
            ->filterTable('merchant_id', $other->id)->assertSee(__('crypto.wallet_checkout.xpub_required'))
            ->filterTable('merchant_id', $this->merchant->id)
            ->mountAction($action)->assertMountedActionModalSee(__('crypto.xpub.authorized'))->call('unmountAction');
        $this->assertDatabaseHas('crypto_btc_xpub_authorizations', [
            'payment_method_id' => $method->id, 'merchant_id' => $this->merchant->id, 'granted_by' => $super->id, 'revoked_at' => null,
        ]);

        $method->assignedMerchants()->detach($this->merchant->id);
        $page->filterTable('merchant_id', null)->callAction($action, data: [
            'merchant_id' => $this->merchant->id, 'operation' => 'revoke', 'mfa_code' => '123456',
        ])->assertHasNoActionErrors()->assertNotified(__('crypto.xpub.revoked'));
        $this->assertDatabaseHas('crypto_btc_xpub_authorizations', [
            'payment_method_id' => $method->id, 'merchant_id' => $this->merchant->id, 'revoked_by' => $super->id,
        ]);
    }

    public function test_merchant_and_agent_can_only_see_their_own_channels_and_cannot_authorize_manual_bitcoin(): void
    {
        $method = $this->unboundBitcoinMethod();
        $outside = Merchant::create(['name' => 'Invisible merchant', 'status' => true]);
        $hidden = $method->replicate(['method_code_uniq']);
        $hidden->fill(['merchant_id' => $outside->id, 'method_code' => 'outside', 'method_name' => 'Private channel'])->save();
        $agent = User::factory()->create(['is_super_admin' => false, 'status' => true]);
        $agent->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $this->merchant->update(['owner_id' => $agent->id]);
        $user = User::factory()->create(['merchant_id' => $this->merchant->id, 'status' => true]);
        $user->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $action = TestAction::make('authorizeBitcoinXpub')->table($method);
        Filament::setCurrentPanel('admin');

        Livewire::actingAs($agent)->test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->assertCanSeeTableRecords([$method])->assertCanNotSeeTableRecords([$hidden])
            ->assertActionHidden($action)
            ->filterTable('merchant_id', $outside->id)->assertCountTableRecords(0);

        Filament::setCurrentPanel('merchant');
        Livewire::actingAs($user)->test(ListPaymentMethods::class)->set('activeTab', 'crypto')
            ->assertCanSeeTableRecords([$method])->assertCanNotSeeTableRecords([$hidden])
            ->assertDontSee($outside->name)->assertActionHidden($action)->assertTableFilterHidden('merchant_id')
            ->call('applyOrderHeaderFilter', 'wallet_asset', 'bitcoin-mainnet:BTC')->assertCanSeeTableRecords([$method])
            ->call('applyOrderHeaderFilter', 'wallet_asset', 'tron-mainnet:USDT')->assertCountTableRecords(0);
    }
}
