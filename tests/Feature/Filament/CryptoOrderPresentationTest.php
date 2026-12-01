<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\CryptoChainEventResource;
use App\Filament\Resources\CryptoLedgerEntryResource;
use App\Filament\Resources\CryptoPaymentReviewResource;
use App\Filament\Resources\CryptoPaymentReviewResource\Pages\ManageCryptoPaymentReviews;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\OrderResource\RelationManagers\CryptoChainEventsRelationManager;
use App\Filament\Resources\OrderResource\RelationManagers\CryptoQuotesRelationManager;
use App\Filament\Support\CryptoFinanceDisplay;
use App\Filament\Support\CryptoOrderDisplay;
use App\Jobs\QueryCryptoAddressCheck;
use App\Models\CryptoAddress;
use App\Models\CryptoAddressCheck;
use App\Models\CryptoAssetBalance;
use App\Models\CryptoChainEvent;
use App\Models\CryptoLedgerEntry;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoPaymentResolution;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderDailyStat;
use App\Services\CryptoOrderStatisticsService;
use App\Services\CryptoPaymentEvidenceService;
use App\Services\OrderStatsAggregator;
use App\Support\Permissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CreatesCryptoFinance;
use Tests\TestCase;

class CryptoOrderPresentationTest extends TestCase
{
    use CreatesCryptoFinance;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareCryptoReview();
        $this->reviewer->givePermissionTo(Permissions::ORDERS_VIEW);
        $this->requester->givePermissionTo(Permissions::ORDERS_VIEW);
        Filament::setCurrentPanel('admin');
        app()->setLocale('zh_CN');
        $this->actingAs($this->reviewer);
        Filament::bootCurrentPanel();
        Queue::fake();
    }

    public function test_order_list_and_detail_display_exact_crypto_net_and_frozen_rates(): void
    {
        Livewire::test(ListOrders::class)->assertOk()->assertSee('0.04039200 ETH')
            ->assertSee('ETH / Ethereum Sepolia')->assertSee(__('crypto.order.summary'))->assertSee('0.00040800 ETH');
        Livewire::test(ViewOrder::class, ['record' => $this->creditedRequest->order_id])->assertOk()
            ->assertSee('0.04039200 ETH')->assertSee('1 USD = 1 USD; 1 ETH = 2500 USD')
            ->assertSee(__('crypto.order.markup', ['rate' => '2']));
    }

    public function test_crypto_order_detail_shows_its_voucher_quotes_and_transfers(): void
    {
        $extra = CryptoChainEvent::factory()->create([
            'merchant_id' => $this->merchant->id, 'crypto_payment_request_id' => $this->creditedRequest->id,
            'amount_units' => '1', 'verified_at' => now(), 'confirmed_at' => now(), 'block_height' => 101,
        ]);
        Livewire::test(ListOrders::class)->assertOk()->assertDontSee($extra->transaction_hash);
        Livewire::test(ViewOrder::class, ['record' => $this->creditedRequest->order_id])->assertOk()
            ->assertSee(__('crypto.order.voucher'))
            ->assertDontSee(__('crypto.review.accounting_state'))
            ->assertDontSee(__('crypto.order.payment_lines'))
            ->assertDontSee(__('crypto.finance.fields.request_id'))
            ->assertDontSee(__('crypto.finance.fields.gross_units'))
            ->assertDontSee(__('crypto.finance.fields.net_units'))
            ->assertSee(__('crypto.review.requests'))
            ->assertSee(__('crypto.order.transfers'))
            ->assertSee($this->creditedRequest->cryptoAddress->address)
            ->assertSee(__('crypto.order.quoted_amount'))
            ->assertSee(__('crypto.order.received_amount'))
            ->assertSee(CryptoFinanceDisplay::amount($this->creditedRequest, $this->creditedRequest->due_units))
            ->assertSee(__('crypto.finance.request_states.credited'))
            ->assertSee($this->chainEvent->transaction_hash)
            ->assertDontSee($extra->transaction_hash)
            ->assertSee(__('crypto.finance.fields.balance_before_units'))
            ->assertActionVisible(TestAction::make('reconcile'))
            ->assertActionVisible(TestAction::make('recheck'))
            ->mountAction('reconcile')
            ->assertMountedActionModalSee(__('crypto.review.acknowledge'));
        $order = Order::query()->findOrFail($this->creditedRequest->order_id);
        Livewire::test(CryptoQuotesRelationManager::class, ['ownerRecord' => $order, 'pageClass' => ViewOrder::class])
            ->assertOk()->assertCanSeeTableRecords([$this->creditedRequest])
            ->assertSee($this->creditedRequest->cryptoAddress->address);
        Livewire::test(CryptoChainEventsRelationManager::class, ['ownerRecord' => $order, 'pageClass' => ViewOrder::class])
            ->assertOk()->assertCanSeeTableRecords([$this->chainEvent, $extra])
            ->assertSee($extra->transaction_hash);
        $this->assertFalse(CryptoLedgerEntryResource::shouldRegisterNavigation());
        $this->assertFalse(CryptoChainEventResource::shouldRegisterNavigation());
        $this->assertFalse(CryptoPaymentReviewResource::shouldRegisterNavigation());
    }

    public function test_order_viewer_without_crypto_finance_permission_does_not_see_balance_snapshots(): void
    {
        $this->reviewer->revokePermissionTo(Permissions::CRYPTO_FINANCE_VIEW);

        Livewire::test(ViewOrder::class, ['record' => $this->creditedRequest->order_id])->assertOk()
            ->assertSee(__('crypto.order.voucher'))
            ->assertSee($this->chainEvent->transaction_hash)
            ->assertSee(__('crypto.order.quoted_amount'))
            ->assertDontSee(__('crypto.finance.fields.balance_before_units'))
            ->assertDontSee(__('crypto.finance.fields.debt_before_units'));
    }

    public function test_uncredited_crypto_order_shows_transfers_without_a_voucher(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $event = CryptoChainEvent::query()->where('crypto_payment_request_id', $request->id)->sole();

        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertSee(__('crypto.order.no_voucher'))
            ->assertDontSee(__('crypto.review.accounting_state'))
            ->assertDontSee(__('crypto.order.review'))
            ->assertSee(__('crypto.review.requests'))
            ->assertSee(__('crypto.order.transfers'))
            ->assertDontSee($event->transaction_hash);
        $reviewOrder = Order::query()->findOrFail($request->order_id);
        Livewire::test(CryptoQuotesRelationManager::class, ['ownerRecord' => $reviewOrder, 'pageClass' => ViewOrder::class])
            ->assertOk()->assertSee(CryptoFinanceDisplay::amount($request, $request->due_units))
            ->assertSee(__('crypto.finance.request_states.review'));
        Livewire::test(CryptoChainEventsRelationManager::class, ['ownerRecord' => $reviewOrder, 'pageClass' => ViewOrder::class])
            ->assertOk()->assertSee($event->transaction_hash)
            ->assertSee(CryptoFinanceDisplay::amount($event, $event->amount_units));
    }

    public function test_uncredited_order_does_not_display_zero_usd_as_crypto_income(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $this->assertSame(__('crypto.order.uncredited'), CryptoOrderDisplay::amount($request->order));
        Livewire::test(ListOrders::class)->assertOk()->assertSee(__('crypto.order.uncredited'));
    }

    public function test_reviewer_action_credits_actual_amount_and_exposes_immutable_audit(): void
    {
        $request = $this->newReviewPayment('20000000000000000', true);
        $code = $this->cryptoCode($this->reviewer);
        $this->refreshCryptoHistory();
        $hash = app(CryptoPaymentEvidenceService::class)->capture($request->order)['hash'];
        Livewire::test(ManageCryptoPaymentReviews::class)->assertOk()->assertCanSeeTableRecords([$request->order])
            ->callAction(TestAction::make('reconcile')->table($request->order), [
                'request_key' => (string) Str::uuid(), 'evidence_hash' => $hash, 'reason' => '<script>review</script>',
                'acknowledge' => true, 'mfa_code' => $code,
            ])->assertHasNoActionErrors()->assertNotified();
        $this->assertNotNull($request->order->fresh()->paid_at);
        $this->assertSame('0.01980000 ETH', CryptoOrderDisplay::amount($request->order->fresh()));
        Livewire::test(ManageCryptoPaymentReviews::class)->mountAction(TestAction::make('view')->table($request->order))
            ->assertMountedActionModalSee('0.01980000 ETH')->assertMountedActionModalSee('&lt;script&gt;', escape: false);
        Http::assertNothingSent();
    }

    public function test_merchant_can_read_but_cannot_submit_manual_resolution_or_recheck(): void
    {
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $order = $this->creditedRequest->order;
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertSee($this->creditedRequest->cryptoAddress->address)
            ->assertActionHidden(TestAction::make('reconcile'))
            ->assertActionHidden(TestAction::make('recheck'));
        Livewire::test(ManageCryptoPaymentReviews::class)->assertOk()->assertCanSeeTableRecords([$order])
            ->assertActionHidden(TestAction::make('reconcile')->table($order))
            ->assertActionHidden(TestAction::make('recheck')->table($order))
            ->call('mountAction', 'reconcile', [], ['table' => true, 'recordKey' => (string) $order->id])
            ->assertSet('mountedActions', []);
        $this->assertSame(0, CryptoPaymentResolution::query()->count());
        $this->assertFalse(CryptoPaymentReviewResource::canCreate());
    }

    public function test_reconciliation_page_uses_current_ownership_for_direct_records(): void
    {
        $this->merchant->update(['owner_id' => null]);
        Livewire::test(ManageCryptoPaymentReviews::class)->assertCanNotSeeTableRecords([$this->creditedRequest->order]);
        $this->assertFalse(CryptoPaymentReviewResource::canView($this->creditedRequest->order));
    }

    public function test_fee_report_obeys_order_filters_and_reversals_without_counting_original_and_adjustment_twice(): void
    {
        $service = app(CryptoOrderStatisticsService::class);
        $query = Order::query()->where('merchant_id', $this->merchant->id);
        $row = $service->summarize($query)[0];
        $this->assertSame('0.00040800 ETH', $row['fee']);
        $this->assertSame('0.04039200 ETH', $row['net']);
        $this->assertSame([], $service->summarize((clone $query)->where('order_no', 'missing')));
        $this->chainEvent->update(['orphaned_at' => now(), 'confirmed_at' => null]);
        $this->reconcileCrypto();
        $row = $service->summarize($query)[0];
        $this->assertSame('0.00000000 ETH', $row['fee']);
        $this->assertSame('0.00000000 ETH', $row['net']);
        $this->assertSame(1, $row['count']);
        $this->assertSame(__('crypto.order.reversed'), CryptoOrderDisplay::state($this->creditedRequest->order->fresh()));
        app(OrderStatsAggregator::class)->aggregateDate(now());
        $this->assertSame(1, (int) OrderDailyStat::query()->sum('paid_orders'));
        $this->assertSame('0.00', $this->merchant->fresh()->balance);
    }

    public function test_fee_report_does_not_include_other_merchants_or_fiat_income(): void
    {
        $this->makeOrder('fiat', 'fiat', ['settlement_amount' => '99', 'status' => 'paid']);
        $other = Merchant::create(['name' => 'Other', 'status' => true]);
        $this->assertSame([], app(CryptoOrderStatisticsService::class)->summarize(Order::query()->where('merchant_id', $other->id)));
        $rows = app(CryptoOrderStatisticsService::class)->summarize(Order::query());
        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['count']);
    }

    public function test_recheck_action_does_not_modify_balance(): void
    {
        $order = $this->creditedRequest->order;
        Livewire::test(ManageCryptoPaymentReviews::class)->callAction(TestAction::make('recheck')->table($order), [
            'reason' => 'Provider recovered', 'mfa_code' => $this->cryptoCode($this->reviewer),
        ])->assertHasNoActionErrors()->assertNotified();
        $this->assertSame('manual_recheck', $this->creditedRequest->fresh()->review_reason);
        $this->assertSame('recheck', CryptoPaymentResolution::query()->sole()->action);
        $this->assertSame($this->income->amount_units, $this->assetBalance->fresh()->balance_units);
        Queue::assertPushed(QueryCryptoAddressCheck::class, 1);
        $this->assertSame('recheck', CryptoAddressCheck::query()->sole()->kind);
        CryptoAddressCheck::query()->sole()->update(['status' => 'completed', 'completed_at' => now()]);
        Livewire::test(ManageCryptoPaymentReviews::class)->callAction(TestAction::make('recheck')->table($order), [
            'reason' => 'New verification requested', 'mfa_code' => $this->cryptoCode($this->reviewer),
        ])->assertHasNoActionErrors()->assertNotified();
        Queue::assertPushed(QueryCryptoAddressCheck::class, 2);
        $this->assertSame('pending', CryptoAddressCheck::query()->latest('id')->first()->status);
    }

    public function test_merchant_order_query_enqueues_immediately_without_financial_permissions_or_external_http(): void
    {
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $order = $this->creditedRequest->order;
        Livewire::test(ListOrders::class)->assertActionVisible(TestAction::make('queryCryptoAddress')->table($order))
            ->assertActionHidden(TestAction::make('queryOrderStatus')->table($order))
            ->callAction(TestAction::make('queryCryptoAddress')->table($order))->assertNotified();
        $check = CryptoAddressCheck::query()->sole();
        $this->assertSame($order->merchant_id, $check->merchant_id);
        $this->assertSame($this->requester->id, $check->requested_by);
        $this->assertSame('pending', $check->status);
        Queue::assertPushed(QueryCryptoAddressCheck::class, 1);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertDontSee(__('crypto.address_check.section'))
            ->assertActionVisible(TestAction::make('queryCryptoAddress'));
        $this->assertSame($this->income->amount_units, $this->assetBalance->fresh()->balance_units);
        Http::assertNothingSent();
    }

    public function test_fiat_orders_keep_the_gateway_query_and_hide_the_address_query(): void
    {
        $order = $this->makeOrder('fiat-query', 'fiat-query');
        Livewire::test(ListOrders::class)->assertActionHidden(TestAction::make('queryCryptoAddress')->table($order))
            ->assertActionVisible(TestAction::make('queryOrderStatus')->table($order));
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertDontSee(__('crypto.order.voucher'))
            ->assertDontSee(__('crypto.order.payment_lines'))
            ->assertDontSee(__('crypto.review.requests'))
            ->assertDontSee(__('crypto.order.transfers'))
            ->assertActionHidden(TestAction::make('reconcile'))
            ->assertActionHidden(TestAction::make('recheck'));
        Queue::assertNotPushed(QueryCryptoAddressCheck::class);
    }

    public function test_address_query_rechecks_ownership_after_the_order_page_was_loaded(): void
    {
        $order = $this->creditedRequest->order;
        $page = Livewire::test(ListOrders::class)->assertCanSeeTableRecords([$order]);
        $this->merchant->update(['owner_id' => null]);
        $page->call('mountAction', 'queryCryptoAddress', [], ['table' => true, 'recordKey' => (string) $order->id])
            ->assertSet('mountedActions', []);
        Queue::assertNotPushed(QueryCryptoAddressCheck::class);
        $this->assertDatabaseCount('crypto_address_checks', 0);
    }

    public function test_same_asset_on_different_networks_has_separate_exact_fee_totals(): void
    {
        foreach (['ethereum-sepolia', 'tron-shasta'] as $network) {
            $order = $this->makeOrder($network, $network, ['payment_type' => 'crypto', 'status' => 'paid', 'paid_at' => now()]);
            $address = CryptoAddress::factory()->create(['merchant_id' => $this->merchant->id, 'order_id' => $order->id,
                'payment_method_id' => $this->creditedRequest->payment_method_id, 'network' => $network,
                'address' => $network === 'tron-shasta' ? 'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb' : '0x'.str_repeat('f', 40)]);
            $request = CryptoPaymentRequest::factory()->create(['merchant_id' => $this->merchant->id,
                'order_id' => $order->id, 'payment_method_id' => $this->creditedRequest->payment_method_id,
                'crypto_address_id' => $address->id, 'network' => $network, 'asset' => 'USDT', 'decimals' => 6, 'status' => 'credited']);
            $balance = CryptoAssetBalance::factory()->create(['merchant_id' => $this->merchant->id,
                'network' => $network, 'asset' => 'USDT', 'balance_units' => '999999']);
            CryptoLedgerEntry::factory()->create(['merchant_id' => $this->merchant->id, 'order_id' => $order->id,
                'crypto_payment_request_id' => $request->id, 'crypto_asset_balance_id' => $balance->id,
                'network' => $network, 'asset' => 'USDT', 'gross_units' => '1000000', 'fee_units' => '1', 'amount_units' => '999999']);
        }
        $rows = app(CryptoOrderStatisticsService::class)->summarize(Order::query());
        $usdt = array_values(array_filter($rows, fn (array $row): bool => $row['asset'] === 'USDT'));
        $this->assertCount(2, $usdt);
        $this->assertSame(['ethereum-sepolia', 'tron-shasta'], array_column($usdt, 'network'));
        $this->assertSame(['0.000001 USDT', '0.000001 USDT'], array_column($usdt, 'fee'));
        $this->assertSame(['0.999999 USDT', '0.999999 USDT'], array_column($usdt, 'net'));
    }
}
