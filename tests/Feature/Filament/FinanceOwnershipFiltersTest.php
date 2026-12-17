<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\MerchantBalanceTransactionResource\Pages\ListMerchantBalanceTransactions;
use App\Filament\Resources\MerchantFundFreezeResource\Pages\ListMerchantFundFreezes;
use App\Filament\Resources\MerchantWithdrawalResource\Pages\ListMerchantWithdrawals;
use App\Filament\Resources\OrderSettlementResource\Pages\ListOrderSettlements;
use App\Models\Application;
use App\Models\Merchant;
use App\Models\MerchantBalanceTransaction;
use App\Models\MerchantFundFreeze;
use App\Models\MerchantWithdrawal;
use App\Models\OrderSettlement;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class FinanceOwnershipFiltersTest extends TestCase
{
    use CreatesTestOrders;
    use RefreshDatabase;

    /** @param array<string, array{string, string}> $singleFilters */
    #[TestWith([ListMerchantBalanceTransactions::class, ['type' => ['manual_adjust', 'order_paid']]])]
    #[TestWith([ListMerchantFundFreezes::class, ['source' => ['fixed', 'rolling'], 'status' => ['frozen', 'released']]])]
    #[TestWith([ListMerchantWithdrawals::class, ['status' => ['pending', 'approved']]])]
    #[TestWith([ListOrderSettlements::class, ['status' => ['pending', 'settled'], 'mode' => ['immediate', 'shipped']]])]
    public function test_finance_filters_follow_role_and_merchant_ownership(string $pageClass, array $singleFilters): void
    {
        $this->createMerchantAndApplication();
        $admin = User::factory()->create(['is_super_admin' => true, 'merchant_id' => null]);
        $agent = User::factory()->create(['merchant_id' => null]);
        $otherAgent = User::factory()->create(['merchant_id' => null]);
        $agent->givePermissionTo(Permissions::FINANCE_VIEW, Permissions::FUND_FREEZES_VIEW);
        $this->merchant->update(['owner_id' => $agent->id]);
        $otherMerchant = Merchant::create(['name' => 'Outside Finance Merchant', 'owner_id' => $otherAgent->id]);
        $otherApplication = Application::createWithCredentials([
            'merchant_id' => $otherMerchant->id,
            'name' => 'Outside Finance App',
            'website' => 'https://outside.example.com',
        ]);
        $ownRecord = $this->financeRecord($pageClass, $this->merchant, $this->application, $admin);
        $otherRecord = $this->financeRecord($pageClass, $otherMerchant, $otherApplication, $admin);

        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();
        $adminPage = Livewire::actingAs($admin)->test($pageClass)
            ->assertTableFilterVisible('agent_id')
            ->assertTableFilterVisible('merchant_id')
            ->assertSeeHtmlInOrder(['data-order-header-filter="agent_id"', 'data-order-header-filter="merchant_id"'])
            ->assertCanSeeTableRecords([$ownRecord, $otherRecord])
            ->call('applyOrderHeaderFilter', 'agent_id', (string) $agent->id)
            ->assertCanSeeTableRecords([$ownRecord])
            ->assertCanNotSeeTableRecords([$otherRecord])
            ->call('applyOrderHeaderFilter', 'merchant_id', (string) $otherMerchant->id)
            ->assertCountTableRecords(0)
            ->call('applyOrderHeaderFilter', 'agent_id', (string) $otherAgent->id)
            ->assertCanSeeTableRecords([$otherRecord])
            ->assertCanNotSeeTableRecords([$ownRecord])
            ->assertCanRenderTableColumn('merchant.owner.name')
            ->assertTableColumnStateSet('merchant.owner.name', $otherAgent->name, record: $otherRecord);

        $adminPage->call('applyOrderHeaderFilter', 'agent_id', '')
            ->call('applyOrderHeaderFilter', 'merchant_id', '')
            ->set('tableDeferredFilters.agent_id.values', [(string) $agent->id]);
        foreach ($singleFilters as $filter => [$matching, $notMatching]) {
            $adminPage->assertSeeHtml('data-order-header-filter="'.$filter.'"')
                ->call('applyOrderHeaderFilter', $filter, $matching)
                ->assertSet('tableFilters.'.$filter.'.value', $matching)
                ->assertSet('tableDeferredFilters.'.$filter.'.value', $matching)
                ->assertSet('tableDeferredFilters.agent_id.values', [(string) $agent->id])
                ->assertCanSeeTableRecords([$ownRecord, $otherRecord])
                ->call('applyOrderHeaderFilter', $filter, $notMatching)
                ->assertCountTableRecords(0)
                ->call('applyOrderHeaderFilter', $filter, '')
                ->assertSet('tableFilters.'.$filter.'.value', null)
                ->assertCanSeeTableRecords([$ownRecord, $otherRecord]);
        }

        $agentPage = Livewire::actingAs($agent)->test($pageClass)
            ->assertTableFilterHidden('agent_id')
            ->assertTableFilterVisible('merchant_id')
            ->assertCanNotRenderTableColumn('merchant.owner.name')
            ->assertCanRenderTableColumn('merchant.name')
            ->assertDontSeeHtml('data-order-header-filter="agent_id"')
            ->assertSeeHtml('data-order-header-filter="merchant_id"')
            ->assertCanSeeTableRecords([$ownRecord])
            ->assertCanNotSeeTableRecords([$otherRecord]);
        $this->assertSame([$this->merchant->id], array_keys($agentPage->instance()->getTable()->getFilter('merchant_id')->getOptions()));
        $agentPage->call('applyOrderHeaderFilter', 'merchant_id', (string) $otherMerchant->id)->assertStatus(422);
        Livewire::actingAs($agent)->test($pageClass)->call('applyOrderHeaderFilter', 'agent_id', (string) $agent->id)->assertForbidden();

        Filament::setCurrentPanel('merchant');
        $merchantUser = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $merchantUser->givePermissionTo(Permissions::FINANCE_VIEW, Permissions::FUND_FREEZES_VIEW);
        Livewire::actingAs($merchantUser)->test($pageClass)
            ->assertTableFilterHidden('agent_id')
            ->assertTableFilterHidden('merchant_id')
            ->assertCanNotRenderTableColumn('merchant.owner.name')
            ->assertCanNotRenderTableColumn('merchant.name')
            ->assertDontSeeHtml('data-order-header-filter="merchant_id"')
            ->assertCanSeeTableRecords([$ownRecord])
            ->assertCanNotSeeTableRecords([$otherRecord])
            ->call('applyOrderHeaderFilter', 'merchant_id', (string) $this->merchant->id)->assertForbidden();
    }

    private function financeRecord(string $pageClass, Merchant $merchant, Application $application, User $admin): Model
    {
        return match ($pageClass) {
            ListMerchantBalanceTransactions::class => MerchantBalanceTransaction::create([
                'merchant_id' => $merchant->id,
                'type' => MerchantBalanceTransaction::TYPE_MANUAL_ADJUST,
                'amount' => '10.00',
                'balance_before' => '0.00',
                'balance_after' => '10.00',
            ]),
            ListMerchantFundFreezes::class => MerchantFundFreeze::create([
                'merchant_id' => $merchant->id,
                'amount' => '10.00',
                'status' => MerchantFundFreeze::STATUS_FROZEN,
                'reason' => 'Fixed reserve',
                'frozen_at' => now(),
            ]),
            ListMerchantWithdrawals::class => MerchantWithdrawal::create([
                'merchant_id' => $merchant->id,
                'amount' => '10.00',
                'status' => MerchantWithdrawal::STATUS_PENDING,
                'requested_by' => $admin->id,
            ]),
            ListOrderSettlements::class => OrderSettlement::create([
                'merchant_id' => $merchant->id,
                'order_id' => $this->makeOrder('FIN-'.$merchant->id, 'SHOP-FIN-'.$merchant->id, [
                    'merchant_id' => $merchant->id,
                    'application_id' => $application->id,
                ])->id,
                'amount' => '10.00',
                'remaining_amount' => '10.00',
                'mode' => 'immediate',
                'cycle_days' => 7,
                'status' => OrderSettlement::STATUS_PENDING,
            ]),
        };
    }
}
