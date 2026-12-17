<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\ChargebackOrders\ChargebackOrderResource;
use App\Filament\Resources\CryptoChainEventResource;
use App\Filament\Resources\CryptoLedgerEntryResource;
use App\Filament\Resources\CryptoPaymentReviewResource;
use App\Filament\Resources\CryptoPaymentReviewResource\Pages\ManageCryptoPaymentReviews;
use App\Filament\Resources\CustomerServiceOrderResource;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\RefundOrders\RefundOrderResource;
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
use App\Models\CryptoWebhookReceipt;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\OrderDailyStat;
use App\Services\CryptoOrderStatisticsService;
use App\Services\OrderStatsAggregator;
use App\Support\Permissions;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\Constraints\SeeInOrder;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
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
        $network = __('crypto.finance.networks.'.$this->creditedRequest->network);

        Livewire::test(ListOrders::class)->assertOk()->assertSee('0.04039200 ETH')
            ->assertDontSee($network.' · '.CryptoOrderDisplay::state($this->creditedRequest->order))
            ->assertDontSee(__('crypto.order.summary'))
            ->call('toggleOrderSummary')->assertSee(__('crypto.order.summary'))->assertSee($network)->assertSee('0.00040800 ETH');
        Livewire::test(ViewOrder::class, ['record' => $this->creditedRequest->order_id])->assertOk()
            ->assertSee('0.04039200 ETH')->assertSee('1 USD = 1 USD; 1 ETH = 2500 USD')
            ->assertSee(__('crypto.order.markup', ['rate' => '2']));
    }

    public function test_order_list_separates_crypto_verification_and_review_and_displays_the_customer_email(): void
    {
        $verifying = $this->newReviewPayment($this->creditedRequest->due_units);
        $verifying->update(['status' => 'confirming', 'review_reason' => null]);
        $verifying->order->update(['status' => Order::STATUS_CRYPTO_VERIFYING, 'customer_email' => 'buyer@example.test']);
        $review = $this->newReviewPayment('100');
        $review->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->creditedRequest->update(['status' => 'review', 'review_reason' => 'credited_chain_reorg']);

        $page = Livewire::test(ListOrders::class)->assertOk()
            ->assertSee('已入账待复核')
            ->assertTableColumnVisible('customer_email')->assertSee('buyer@example.test')
            ->assertTableColumnFormattedStateSet('status', '核验中', $verifying->order)
            ->assertTableColumnHasDescription('status', null, $verifying->order)
            ->assertTableColumnHasDescription('status', null, $review->order)
            ->filterTable('status', [Order::STATUS_CRYPTO_VERIFYING])
            ->assertCanSeeTableRecords([$verifying->order])->assertCanNotSeeTableRecords([$review->order, $this->creditedRequest->order])
            ->filterTable('status', [Order::STATUS_CRYPTO_REVIEW])
            ->assertCanSeeTableRecords([$review->order])->assertCanNotSeeTableRecords([$verifying->order, $this->creditedRequest->order])
            ->filterTable('status', ['crypto_credited_review'])
            ->assertCanSeeTableRecords([$this->creditedRequest->order])->assertCanNotSeeTableRecords([$review->order, $verifying->order])
            ->assertTableColumnFormattedStateSet('status', '待发货', $this->creditedRequest->order)
            ->filterTable('status', [Order::STATUS_CRYPTO_REVIEW, 'crypto_credited_review'])
            ->assertCanSeeTableRecords([$review->order, $this->creditedRequest->order])->assertCanNotSeeTableRecords([$verifying->order]);
        $item = OrderResource::getNavigationItems()[0];
        $this->assertSame('1', $item->getBadge());
        $this->assertSame(OrderResource::getUrl(), $item->getUrl());
        $url = $item->getExtraAttributeBag()->get('data-order-status-url');
        $this->assertSame(OrderResource::getUrl('index', ['filters' => ['status' => ['values' => [Order::STATUS_CRYPTO_REVIEW]]]]), $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        Livewire::withQueryParams($params)->test(ListOrders::class)
            ->assertSet('tableFilters.status.values', [Order::STATUS_CRYPTO_REVIEW])
            ->assertCanSeeTableRecords([$review->order])
            ->assertCanNotSeeTableRecords([$verifying->order, $this->creditedRequest->order]);

        Livewire::test(ViewOrder::class, ['record' => $this->creditedRequest->order_id])->assertOk()
            ->assertSchemaComponentStateSet('cryptoVoucher.crypto_voucher_status', '待发货', 'infolist')
            ->assertSee('已入账交易发生链重组');

        $verifying->chainEvents()->update(['block_time' => now()->subHours(25)]);
        $page->removeTableFilters()
            ->assertTableColumnHasDescription('status', '链上核验已满 24 小时', $verifying->order);
        $this->assertNull($page->instance()->getTable()->getFilter('crypto_verification_overdue', withHidden: true));

        CryptoChainEvent::factory()->create([
            'merchant_id' => $verifying->merchant_id, 'crypto_payment_request_id' => $verifying->id,
            'verified_at' => now(), 'block_time' => now()->subHour(),
        ]);
        $page->call('$refresh')->assertTableColumnHasDescription('status', null, $verifying->order);
    }

    public function test_confirmed_order_awaiting_shipment_stays_out_of_the_pending_review_count_after_a_new_chain_warning(): void
    {
        $this->merchant->update(['settlement_mode' => 'shipped']);
        $request = $this->newReviewPayment('20000000000000000', late: true);
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->assertSame('1', OrderResource::getNavigationBadge());

        $this->reconcileCrypto($request);
        $this->assertSame('paid', $request->order->fresh()->status);
        $this->assertNull(OrderResource::getNavigationBadge());

        $request->refresh()->update(['review_reason' => 'resolved_evidence_changed']);
        $this->assertNull(OrderResource::getNavigationBadge());
        Livewire::test(ListOrders::class)
            ->filterTable('status', [Order::STATUS_CRYPTO_REVIEW])->assertCountTableRecords(0)
            ->filterTable('status', ['crypto_credited_review'])->assertCanSeeTableRecords([$request->order])
            ->assertCanNotSeeTableRecords([$this->creditedRequest->order])
            ->assertTableColumnFormattedStateSet('status', '待发货', $request->order);
    }

    public function test_only_the_order_list_menu_shows_reviews_within_the_merchants_scope(): void
    {
        $other = Merchant::create(['name' => 'Other']);
        $review = ['payment_type' => 'crypto', 'status' => Order::STATUS_CRYPTO_REVIEW];
        $this->makeOrder('OTHER', 'OTHER', ['merchant_id' => $other->id, ...$review]);
        $this->makeOrder('DELETED', 'DELETED', $review)->delete();
        $this->requester->givePermissionTo(Permissions::CUSTOMER_SERVICE_ORDERS_VIEW);
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $this->assertNull(OrderResource::getNavigationItems()[0]->getBadge());

        $this->makeOrder('OWN', 'OWN', $review);

        $items = collect(Filament::getNavigation())
            ->flatMap(fn (NavigationGroup $group): array => collect($group->getItems())->all())
            ->keyBy(fn (NavigationItem $item): string => $item->getKey());
        $this->assertSame('1', $items[OrderResource::class]->getBadge());
        $this->assertSame('1 笔待审核的链上订单', $items[OrderResource::class]->getBadgeTooltip());
        $this->assertSame(OrderResource::getUrl('index', ['filters' => ['status' => ['values' => [Order::STATUS_CRYPTO_REVIEW]]]]),
            $items[OrderResource::class]->getExtraAttributeBag()->get('data-order-status-url'));
        $this->assertNull($items[CustomerServiceOrderResource::class]->getBadge());
        $this->assertNull($items[RefundOrderResource::class]->getBadge());
        $this->assertNull($items[ChargebackOrderResource::class]->getBadge());

        $this->requester->syncPermissions([Permissions::CUSTOMER_SERVICE_ORDERS_VIEW]);
        $this->assertNull(OrderResource::getNavigationBadge());
    }

    public function test_customer_email_follows_the_order_reference_by_default_in_both_panels(): void
    {
        $this->creditedRequest->order->update(['customer_email' => 'buyer@example.test']);
        foreach (['admin' => $this->reviewer, 'merchant' => $this->requester] as $panel => $user) {
            Filament::setCurrentPanel($panel);
            $this->actingAs($user);
            $page = Livewire::test(ListOrders::class)->assertOk()->assertSee('buyer@example.test');
            $columns = array_keys($page->instance()->getTable()->getVisibleColumns());
            $this->assertSame('customer_email', $columns[array_search('order_no', $columns, true) + 1]);
        }
    }

    public function test_verification_details_use_the_latest_check_for_this_transaction(): void
    {
        $this->creditedRequest->quote_snapshot = [
            ...$this->creditedRequest->quote_snapshot, 'verification_policy' => ['minimum_confirmations' => 6],
        ];
        $request = $this->newReviewPayment($this->creditedRequest->due_units);
        $request->update(['status' => 'confirming', 'review_reason' => null]);
        $request->order->update(['status' => Order::STATUS_CRYPTO_VERIFYING]);
        $event = $request->chainEvents()->sole();
        $event->update(['confirmed_at' => null]);
        $target = $event->block_height + 5;
        CryptoWebhookReceipt::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'transaction_hash' => $event->transaction_hash, 'status' => 'confirming', 'last_checked_at' => now()->subMinute(),
            'next_attempt_at' => now()->addMinutes(5), 'confirmation_block_height' => $event->block_height,
            'confirmation_target_height' => $target, 'observed_confirmations' => 2,
        ]);

        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertSee('核验中')->assertSee('交易入块时间')->assertSee($event->block_time->timezone(FilamentTimezone::get())->format('Y/m/d H:i:s'))
            ->assertSee('链上确认数')->assertSee('2 / 6')
            ->assertSee('最近核验时间')->assertSee('下次核验')->assertSee('目标区块高度 '.$target)
            ->assertActionDoesNotExist(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'));
    }

    public function test_crypto_order_detail_shows_its_voucher_quotes_and_transfers(): void
    {
        $extra = CryptoChainEvent::factory()->create([
            'merchant_id' => $this->merchant->id, 'crypto_payment_request_id' => $this->creditedRequest->id,
            'amount_units' => '1', 'verified_at' => now(), 'confirmed_at' => now(), 'block_height' => 101,
        ]);
        $this->reviewer->givePermissionTo([Permissions::ORDERS_REFUND, Permissions::ORDERS_CHARGEBACK]);
        $this->creditedRequest->order->update(['status' => 'paid', 'paid_at' => now()]);
        Livewire::test(ListOrders::class)->assertOk()->assertDontSee($extra->transaction_hash);
        Livewire::test(ViewOrder::class, ['record' => $this->creditedRequest->order_id])->assertOk()
            ->assertSee(__('crypto.order.voucher'))
            ->assertSee('查询链上交易')
            ->assertSee('已入账报价')
            ->assertDontSee('2 笔转账')
            ->assertDontSee(__('crypto.order.order_transfer_summary'))
            ->assertSee('2 笔已确认')
            ->assertSeeInOrder([__('crypto.order.received_amount'), '0.04080000 ETH', __('crypto.order.fee'), '0.00040800 ETH', __('crypto.order.net'), '0.04039200 ETH'])
            ->assertActionHidden(TestAction::make('refund'))
            ->assertActionHidden(TestAction::make('chargeback'))
            ->assertSee('复制')
            ->assertDontSee('crypto.order.copy')
            ->assertDontSee(__('crypto.review.accounting_state'))
            ->assertDontSee(__('crypto.order.payment_lines'))
            ->assertDontSee(__('crypto.finance.fields.request_id'))
            ->assertDontSee(__('crypto.finance.fields.gross_units'))
            ->assertDontSee(__('crypto.finance.fields.net_units'))
            ->assertDontSee(__('crypto.review.requests'))
            ->assertDontSee(__('crypto.order.transfers'))
            ->assertSee($this->creditedRequest->cryptoAddress->address)
            ->assertSee(__('crypto.order.quoted_amount'))
            ->assertSee(__('crypto.order.received_amount'))
            ->assertSee(CryptoFinanceDisplay::amount($this->creditedRequest, $this->creditedRequest->due_units))
            ->assertSee(__('crypto.finance.request_states.credited'))
            ->assertSee($this->chainEvent->transaction_hash)
            ->assertSee($extra->transaction_hash)
            ->assertSee(__('crypto.finance.chain_states.confirmed'))
            ->assertSee(__('crypto.order.chain_verified_at'))
            ->assertSee(__('crypto.order.chain_confirmed_at'))
            ->assertSee($this->chainEvent->verified_at->timezone(FilamentTimezone::get())->format('Y/m/d H:i:s'))
            ->assertSee($this->chainEvent->confirmed_at->timezone(FilamentTimezone::get())->format('Y/m/d H:i:s'))
            ->assertDontSee(__('crypto.finance.fields.review_reason'))
            ->assertDontSee(__('crypto.finance.fields.balance_before_units'))
            ->assertDontSee(__('crypto.finance.fields.balance_after_units'))
            ->assertDontSee(__('crypto.finance.fields.debt_before_units'))
            ->assertDontSee(__('crypto.finance.fields.debt_after_units'))
            ->assertActionVisible(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'))
            ->assertActionHasLabel(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'), '纠正账务')
            ->assertActionVisible(TestAction::make('recheck')->schemaComponent('cryptoVoucher', 'infolist'))
            ->mountAction(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'))
            ->assertMountedActionModalSee(__('crypto.review.acknowledge'));
        $this->assertFalse(CryptoLedgerEntryResource::shouldRegisterNavigation());
        $this->assertFalse(CryptoChainEventResource::shouldRegisterNavigation());
        $this->assertFalse(CryptoPaymentReviewResource::shouldRegisterNavigation());
    }

    public function test_uncredited_crypto_order_shows_transfers_in_blockchain_details(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $event = CryptoChainEvent::query()->where('crypto_payment_request_id', $request->id)->sole();

        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertDontSee(__('crypto.order.no_voucher'))
            ->assertDontSee(__('crypto.review.accounting_state'))
            ->assertDontSee(__('crypto.order.review'))
            ->assertSee(__('crypto.order.uncredited'))
            ->assertSee(__('crypto.finance.request_states.review'))
            ->assertSee(__('crypto.finance.fields.review_reason'))
            ->assertSeeInOrder(['多付，需复核', __('crypto.finance.fields.review_reason'), 'overpayment'])
            ->assertDontSee(__('crypto.review.requests'))
            ->assertDontSee(__('crypto.order.transfers'))
            ->assertSee($event->transaction_hash)
            ->assertSee(CryptoFinanceDisplay::amount($event, $event->amount_units))
            ->assertSee(__('crypto.finance.chain_states.confirmed'))
            ->assertSee('#047857')
            ->assertSee('#b91c1c');
        CryptoChainEvent::factory()->create([
            'merchant_id' => $this->merchant->id, 'crypto_payment_request_id' => $request->id,
            'amount_units' => '5000000000000000', 'event_position' => 'native:1', 'block_height' => 151,
            'verified_at' => now(), 'confirmed_at' => null,
        ]);
        $received = CryptoFinanceDisplay::amount($event, $event->amount_units);
        $withPending = CryptoFinanceDisplay::amount($event, bcadd($event->amount_units, '5000000000000000', 0));

        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertSee(__('crypto.finance.chain_states.confirming'))
            ->assertSee('oklch(0.828 0.189 84.429)')
            ->assertSee($received)
            ->assertDontSee($withPending);
    }

    #[TestWith(['1', '<0.01'])]
    #[TestWith(['40799999999999999', '99.99'])]
    #[TestWith(['40800000000000001', '>100'])]
    #[TestWith(['61200000000000000', '150.00'])]
    public function test_received_percentage_preserves_small_differences_in_chain_units(string $gross, string $percent): void
    {
        $request = $this->newReviewPayment($gross);

        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertSeeInOrder([__('crypto.order.received_amount'), CryptoFinanceDisplay::amount($request, $gross), '('.$percent.'%)', __('crypto.order.fee')]);
    }

    public function test_crypto_order_without_a_transfer_shows_the_quote_in_blockchain_details(): void
    {
        $request = $this->newReviewPayment('20000000000000000', withEvent: false);

        $component = Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertDontSee(__('crypto.finance.fields.receive_address'))
            ->assertSee($request->cryptoAddress->address)
            ->assertSee(CryptoFinanceDisplay::amount($request, $request->due_units));
        $blockchain = $this->blockchainHtml($component->html());
        $this->assertAppearsAfter($blockchain, __('crypto.order.uncredited'), $request->cryptoAddress->address);
        $this->assertAppearsAfter($blockchain, __('crypto.order.uncredited'), CryptoFinanceDisplay::amount($request, $request->due_units));
        $component
            ->assertSee(__('crypto.finance.request_states.review'))
            ->assertSee(__('crypto.review.expires_at'))
            ->assertSee(__('crypto.order.uncredited'))
            ->assertSeeInOrder([CryptoFinanceDisplay::amount($request, '0'), '(0.00%)'])
            ->assertDontSee(__('crypto.order.no_voucher'))
            ->assertDontSee(__('crypto.order.transfer_amount'));
    }

    public function test_blockchain_details_place_each_quotes_transfers_beside_it(): void
    {
        $first = $this->newReviewPayment('20000000000000000');
        $firstEvent = CryptoChainEvent::query()->where('crypto_payment_request_id', $first->id)->sole();
        $secondEvent = CryptoChainEvent::factory()->create([
            'merchant_id' => $this->merchant->id, 'crypto_payment_request_id' => $first->id,
            'amount_units' => '1000000000000000', 'event_position' => 'native:1', 'block_height' => 151,
            'verified_at' => now(), 'confirmed_at' => null,
        ]);
        $secondAddress = CryptoAddress::factory()->create([
            'merchant_id' => $this->merchant->id, 'order_id' => $first->order_id,
            'payment_method_id' => $first->payment_method_id, 'address' => '0x'.str_repeat('2', 40),
        ]);
        $second = CryptoPaymentRequest::factory()->create([
            ...$first->only(['merchant_id', 'payment_method_id', 'network', 'asset', 'decimals', 'quote_snapshot', 'fee_units', 'net_units']),
            'order_id' => $first->order_id, 'crypto_address_id' => $secondAddress->id,
            'due_units' => '5000000000000000', 'status' => 'expired', 'review_reason' => null,
        ]);

        $component = Livewire::test(ViewOrder::class, ['record' => $first->order_id])->assertOk()
            ->assertSeeInOrder([
                __('crypto.order.uncredited'),
                $first->cryptoAddress->address,
                $firstEvent->transaction_hash,
                $secondEvent->transaction_hash,
                $secondAddress->address,
            ])
            ->assertSeeInOrder([
                __('crypto.finance.fields.review_reason'),
                'overpayment',
                __('crypto.finance.request_states.expired'),
            ])
            ->assertDontSee(__('crypto.finance.fields.receive_address'));
        $blockchain = $this->blockchainHtml($component->html());
        $this->assertAppearsAfter($blockchain, __('crypto.order.uncredited'), $first->cryptoAddress->address);
        $this->assertAppearsAfter($blockchain, __('crypto.order.uncredited'), CryptoFinanceDisplay::amount($first, $first->due_units));
        $this->assertAppearsAfter($blockchain, __('crypto.order.uncredited'), $secondAddress->address);
        $this->assertAppearsAfter($blockchain, __('crypto.order.uncredited'), CryptoFinanceDisplay::amount($second, $second->due_units));
        $component
            ->assertSee('1 / 2 笔已确认')
            ->assertSee('(49.01%)')
            ->assertSeeInOrder([__('crypto.order.order_transfer_summary'), '1 笔已确认'])
            ->assertSee(__('crypto.order.quote_status'))
            ->assertSee(__('crypto.order.trade_amount'))
            ->assertSee(__('crypto.finance.request_states.expired'));
    }

    public function test_multiple_quotes_keep_addresses_and_quoted_amounts_out_of_the_order_summary(): void
    {
        $address = CryptoAddress::factory()->create([
            'merchant_id' => $this->merchant->id, 'order_id' => $this->creditedRequest->order_id,
            'payment_method_id' => $this->creditedRequest->payment_method_id,
            'address' => '0x'.str_repeat('9', 40),
        ]);
        $latest = CryptoPaymentRequest::factory()->create([
            ...$this->creditedRequest->only(['merchant_id', 'payment_method_id', 'network', 'asset', 'decimals', 'quote_snapshot', 'fee_units', 'net_units']),
            'order_id' => $this->creditedRequest->order_id, 'crypto_address_id' => $address->id,
            'due_units' => '1000000000000000', 'status' => 'ready', 'review_reason' => null,
        ]);
        $lateTransfer = CryptoChainEvent::factory()->create([
            'merchant_id' => $this->merchant->id, 'crypto_payment_request_id' => $latest->id,
            'amount_units' => '1', 'verified_at' => now(), 'confirmed_at' => now(), 'block_height' => 151,
        ]);
        $creditedAmount = CryptoFinanceDisplay::amount($this->creditedRequest, $this->creditedRequest->due_units);

        $component = Livewire::test(ViewOrder::class, ['record' => $this->creditedRequest->order_id])->assertOk()
            ->assertSee(__('crypto.order.receive_address'))
            ->assertDontSee(__('crypto.finance.fields.receive_address'))
            ->assertSeeInOrder([
                __('crypto.order.order_transfer_summary'),
                '2 笔已确认',
                __('crypto.order.quotes_and_transfers'),
                __('crypto.order.quoted_amount').' '.$creditedAmount,
                $this->creditedRequest->cryptoAddress->address,
                $this->chainEvent->transaction_hash,
                $address->address,
                $lateTransfer->transaction_hash,
            ])
            ->assertSeeInOrder([__('crypto.order.received_amount'), CryptoFinanceDisplay::amount($this->income, $this->income->gross_units), '(100.00%)'])
            ->assertSee(__('crypto.finance.request_states.credited'));
        $blockchain = $this->blockchainHtml($component->html());
        $this->assertMatchesRegularExpression('/wire:key="crypto-quote-'.$this->creditedRequest->id.'"[^>]*\sopen\s*>/s', $blockchain);
        $this->assertDoesNotMatchRegularExpression('/wire:key="crypto-quote-'.$latest->id.'"[^>]*\sopen\s*>/s', $blockchain);
        $summary = explode(__('crypto.order.quotes_and_transfers'), $blockchain, 2)[0];
        $this->assertStringNotContainsString(__('crypto.order.quoted_amount'), $summary);
        $this->assertStringNotContainsString($this->creditedRequest->cryptoAddress->address, $summary);
        $this->assertStringNotContainsString($address->address, $summary);
    }

    public function test_uncredited_order_does_not_display_zero_usd_as_crypto_income(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $this->assertSame(__('crypto.order.uncredited'), CryptoOrderDisplay::amount($request->order));
        Livewire::test(ListOrders::class)->assertOk()
            ->assertTableColumnStateSet('settlement_amount', null, $request->order)
            ->assertDontSee(__('crypto.order.uncredited'));
        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertSee(__('crypto.order.uncredited'));
    }

    public function test_reviewer_action_credits_actual_amount_and_exposes_immutable_audit(): void
    {
        $request = $this->newReviewPayment('20000000000000000', true);
        $code = $this->cryptoCode($this->reviewer);
        $this->refreshCryptoHistory();
        $page = Livewire::test(ManageCryptoPaymentReviews::class)->assertOk()->assertCanSeeTableRecords([$request->order])
            ->mountAction(TestAction::make('reconcile')->table($request->order))
            ->assertMountedActionModalSee(__('crypto.review.errors.checking'));
        $this->completeAddressCheck($request);
        $page->call('refreshCryptoReceipt')
            ->fillForm([
                'reason' => '<script>review</script>',
                'acknowledge' => true, 'mfa_code' => $code,
            ])->callMountedAction()->assertHasNoActionErrors()->assertNotified();
        $this->assertNotNull($request->order->fresh()->paid_at);
        $this->assertSame('0.01980000 ETH', CryptoOrderDisplay::amount($request->order->fresh()));
        Livewire::test(ManageCryptoPaymentReviews::class)->mountAction(TestAction::make('view')->table($request->order))
            ->assertMountedActionModalSee('0.01980000 ETH')->assertMountedActionModalSee('&lt;script&gt;', escape: false);
        Http::assertNothingSent();
    }

    public function test_reviewer_can_confirm_receipt_from_order_details_and_see_the_new_status(): void
    {
        $this->merchant->update(['settlement_mode' => 'immediate']);
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $code = $this->cryptoCode($this->reviewer);
        $this->refreshCryptoHistory();
        $action = TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist');
        $this->completeAddressCheck($request);

        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertActionHasLabel($action, '确认收款')
            ->callAction($action, [
                'reason' => '已核对链上实收', 'acknowledge' => true, 'mfa_code' => $code,
            ])
            ->assertHasNoActionErrors()
            ->assertNotified()
            ->assertDispatched('refresh-sidebar')
            ->assertSchemaComponentStateSet('cryptoVoucher.crypto_voucher_status', '待结算', 'infolist')
            ->assertActionHasLabel($action, '纠正账务');

        $this->assertNull(OrderResource::getNavigationItems()[0]->getBadge());
        Queue::assertNotPushed(QueryCryptoAddressCheck::class);
        $order = $request->order->fresh();
        $this->assertSame(Order::STATUS_PENDING_SETTLEMENT, $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertSame('19800000000000000', $order->cryptoIncome->amount_units);
        $this->assertSame('accept', $order->latestCryptoResolution->action);
    }

    #[TestWith(['20000000000000000', '0.02000000 ETH', '少收 0.02080000 ETH'])]
    #[TestWith(['40800000000000001', '0.040800000000000001 ETH', '多收 0.000000000000000001 ETH'])]
    #[TestWith(['40800000000000000', '0.04080000 ETH', '足额'])]
    public function test_receipt_confirmation_compares_the_quote_with_confirmed_transfers(
        string $confirmedUnits, string $received, string $difference
    ): void {
        $request = $this->newReviewPayment($confirmedUnits);
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        CryptoChainEvent::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'amount_units' => '1000000000000000', 'verified_at' => now(), 'confirmed_at' => null,
        ]);

        $page = Livewire::test(ViewOrder::class, ['record' => $request->order_id])
            ->mountAction(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'));

        $this->assertThat(
            ['应收金额', '0.04080000 ETH', '已收金额', $received, '差额', $difference],
            new SeeInOrder(strip_tags($page->getMountedActionModalHtml())),
        );
    }

    public function test_merchant_can_read_but_cannot_submit_manual_resolution_or_recheck(): void
    {
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $order = $this->creditedRequest->order;
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertSee($this->creditedRequest->cryptoAddress->address)
            ->assertDontSee(__('crypto.order.fee'))
            ->assertActionDoesNotExist(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'))
            ->assertActionDoesNotExist(TestAction::make('recheck')->schemaComponent('cryptoVoucher', 'infolist'));
        Livewire::test(ManageCryptoPaymentReviews::class)->assertOk()->assertCanSeeTableRecords([$order])
            ->assertActionHidden(TestAction::make('reconcile')->table($order))
            ->assertActionHidden(TestAction::make('recheck')->table($order))
            ->call('mountAction', 'reconcile', [], ['table' => true, 'recordKey' => (string) $order->id])
            ->assertSet('mountedActions', []);
        $this->assertSame(0, CryptoPaymentResolution::query()->count());
        $this->assertFalse(CryptoPaymentReviewResource::canCreate());
    }

    public function test_merchant_with_only_order_view_and_receipt_permission_can_confirm_the_actual_payment(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $code = $this->cryptoCode($this->requester);
        $this->refreshCryptoHistory();
        $action = TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist');

        $page = Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertActionHasLabel($action, '确认收款')
            ->assertActionDoesNotExist(TestAction::make('recheck')->schemaComponent('cryptoVoucher', 'infolist'))
            ->mountAction($action)
            ->assertMountedActionModalSee(__('crypto.review.errors.checking'))
            ->assertMountedActionModalSeeHtml('wire:poll.3s="refreshCryptoReceipt"')
            ->assertMountedActionModalDontSee(__('admin.finance.security.code_label'))
            ->call('refreshCryptoReceipt');
        Queue::assertPushed(QueryCryptoAddressCheck::class, 1);
        $this->completeAddressCheck($request);
        $page->call('refreshCryptoReceipt')
            ->assertMountedActionModalDontSeeHtml('wire:poll.3s')
            ->assertMountedActionModalSee('少收 0.02080000 ETH')
            ->assertMountedActionModalSee(__('crypto.review.merchant_accept_difference'))
            ->assertMountedActionModalDontSee(__('crypto.review.fields.fee_after_units'));
        $this->assertArrayNotHasKey('proposed_fee', $page->get('mountedActions.0.data'));

        $page->fillForm(['reason' => '确认本商户收到的少付款', 'acknowledge' => true, 'mfa_code' => $code])
            ->callMountedAction()->assertHasNoActionErrors()->assertNotified(__('crypto.finance.saved'))
            ->assertActionDoesNotExist($action);

        $order = $request->order->fresh();
        $this->assertSame(Order::STATUS_PENDING_SETTLEMENT, $order->status);
        $this->assertSame('19800000000000000', $order->cryptoIncome->amount_units);
        $this->assertSame($this->requester->id, $order->latestCryptoResolution->operator_id);
        $this->assertSame('accept', $order->latestCryptoResolution->action);
    }

    public function test_merchant_cannot_confirm_from_a_form_opened_before_the_permission_was_revoked(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $code = $this->cryptoCode($this->requester);
        $this->refreshCryptoHistory();
        $this->completeAddressCheck($request);
        $action = TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist');

        $page = Livewire::test(ViewOrder::class, ['record' => $request->order_id])
            ->mountAction($action)->assertActionMounted($action)
            ->fillForm(['reason' => '核对链上收款', 'acknowledge' => true, 'mfa_code' => $code]);
        $this->requester->fresh()->revokePermissionTo(Permissions::CRYPTO_PAYMENTS_CONFIRM);
        $page->call('callMountedAction');

        $this->assertNull($request->order->fresh()->paid_at);
        $this->assertDatabaseMissing('crypto_ledger_entries', ['order_id' => $request->order_id]);
        $this->assertDatabaseMissing('crypto_payment_resolutions', ['order_id' => $request->order_id]);
    }

    public function test_opening_confirmation_automatically_refreshes_stale_history_and_updates_the_amount_before_credit(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $request->update(['history_checked_at' => now()->subMinutes(10)]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $action = TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist');

        $page = Livewire::test(ViewOrder::class, ['record' => $request->order_id])
            ->mountAction($action)
            ->assertMountedActionModalSee(__('crypto.review.errors.checking'))
            ->assertMountedActionModalDontSee(__('admin.finance.security.code_label'));
        $page->unmountAction()->mountAction($action)->call('refreshCryptoReceipt');

        Queue::assertPushed(QueryCryptoAddressCheck::class, 1);
        $this->assertDatabaseHas('crypto_address_checks', [
            'merchant_id' => $request->merchant_id, 'order_id' => $request->order_id,
            'kind' => 'manual', 'requested_by' => $this->requester->id,
        ]);
        CryptoChainEvent::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'amount_units' => '10000000000000000', 'block_height' => 151, 'verified_at' => now(), 'confirmed_at' => now(),
        ]);
        $this->refreshCryptoHistory();
        $this->completeAddressCheck($request);
        $page->call('refreshCryptoReceipt')
            ->assertMountedActionModalSee('0.03000000 ETH')
            ->assertMountedActionModalSee('少收 0.01080000 ETH')
            ->assertMountedActionModalSee(__('admin.finance.security.code_label'));
        $this->assertDatabaseMissing('crypto_payment_resolutions', ['order_id' => $request->order_id]);
        $this->assertDatabaseMissing('crypto_ledger_entries', ['order_id' => $request->order_id]);
        Http::assertNothingSent();
    }

    public function test_unconfirmed_payment_explains_why_confirmation_must_wait(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->chainEvents()->sole()->update(['confirmed_at' => null]);
        $this->completeAddressCheck($request);

        Livewire::test(ViewOrder::class, ['record' => $request->order_id])
            ->mountAction(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'))
            ->assertMountedActionModalSee(__('crypto.review.errors.confirming'))
            ->assertMountedActionModalDontSee(__('admin.finance.security.code_label'))
            ->callMountedAction();

        $this->assertNull($request->order->fresh()->paid_at);
        Queue::assertNotPushed(QueryCryptoAddressCheck::class);
    }

    public function test_review_with_no_transfer_offers_a_query_instead_of_a_zero_credit(): void
    {
        $request = $this->newReviewPayment('0', withEvent: false);
        $this->completeAddressCheck($request);

        Livewire::test(ManageCryptoPaymentReviews::class)
            ->mountAction(TestAction::make('reconcile')->table($request->order))
            ->assertMountedActionModalSee(__('crypto.review.errors.no_payment'))
            ->assertMountedActionModalSee('查询链上交易')
            ->assertMountedActionModalDontSee(__('admin.finance.security.code_label'));
    }

    public function test_confirmation_rechecks_history_when_the_open_form_expires(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $this->completeAddressCheck($request);
        $page = Livewire::test(ViewOrder::class, ['record' => $request->order_id])
            ->mountAction(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'))
            ->assertMountedActionModalSee(__('admin.finance.security.code_label'));
        $this->travel(5)->minutes();

        $page->fillForm(['reason' => '核对实收', 'acknowledge' => true, 'mfa_code' => $this->cryptoCode($this->reviewer)])
            ->callMountedAction()->assertNotified(__('crypto.review.errors.history'));

        $this->assertDatabaseMissing('crypto_ledger_entries', ['order_id' => $request->order_id]);
    }

    #[TestWith(['error', 'check_failed'])]
    #[TestWith(['running', 'check_timeout'])]
    public function test_an_unsuccessful_query_stops_polling_and_never_accepts_the_previous_amount(string $status, string $issue): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $page = Livewire::test(ViewOrder::class, ['record' => $request->order_id])
            ->mountAction(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'));
        CryptoAddressCheck::query()->sole()->update(['status' => $status]);
        $this->travel(2)->minutes();

        $page->call('refreshCryptoReceipt')
            ->assertMountedActionModalSee(__('crypto.review.errors.'.$issue))
            ->assertMountedActionModalDontSeeHtml('wire:poll.3s')
            ->assertMountedActionModalDontSee(__('admin.finance.security.code_label'))
            ->callMountedAction();

        $this->assertDatabaseMissing('crypto_ledger_entries', ['order_id' => $request->order_id]);
        Queue::assertPushed(QueryCryptoAddressCheck::class, 1);
    }

    public function test_merchant_losing_confirmation_access_while_checking_cannot_open_the_refreshed_preview(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $this->requester->syncPermissions([Permissions::ORDERS_VIEW, Permissions::CRYPTO_PAYMENTS_CONFIRM]);
        Filament::setCurrentPanel('merchant');
        $this->actingAs($this->requester);
        $page = Livewire::test(ViewOrder::class, ['record' => $request->order_id])
            ->mountAction(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'));
        $this->requester->fresh()->revokePermissionTo(Permissions::CRYPTO_PAYMENTS_CONFIRM);
        $this->completeAddressCheck($request);

        $page->call('refreshCryptoReceipt')->assertSet('mountedActions', []);

        $this->assertNull($request->order->fresh()->paid_at);
    }

    public function test_finance_reviewer_without_order_view_does_not_start_a_manual_query(): void
    {
        $request = $this->newReviewPayment('20000000000000000');
        $this->reviewer->revokePermissionTo(Permissions::ORDERS_VIEW);

        Livewire::test(ManageCryptoPaymentReviews::class)
            ->mountAction(TestAction::make('reconcile')->table($request->order))
            ->assertMountedActionModalSee(__('admin.finance.security.code_label'));

        Queue::assertNotPushed(QueryCryptoAddressCheck::class);
    }

    private function completeAddressCheck(CryptoPaymentRequest $request): void
    {
        $check = CryptoAddressCheck::query()->firstOrCreate([
            'merchant_id' => $request->merchant_id, 'order_id' => $request->order_id, 'kind' => 'manual',
        ], ['check_key' => (string) Str::uuid(), 'due_at' => now(), 'requested_by' => $this->reviewer->id]);
        $check->update(['status' => 'completed', 'completed_at' => now()]);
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
        ])->assertHasNoActionErrors()->assertNotified()->assertDispatched('refresh-sidebar');
        $this->assertNull(OrderResource::getNavigationItems()[0]->getBadge());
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
            ->assertActionDoesNotExist(TestAction::make('reconcile')->schemaComponent('cryptoVoucher', 'infolist'))
            ->assertActionDoesNotExist(TestAction::make('recheck')->schemaComponent('cryptoVoucher', 'infolist'));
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

    private function blockchainHtml(string $html): string
    {
        $start = strpos($html, __('crypto.order.voucher'));
        $this->assertNotFalse($start);

        return substr($html, $start);
    }

    private function assertAppearsAfter(string $html, string $marker, string $value): void
    {
        $markerAt = strpos($html, $marker);
        $valueAt = strpos($html, $value);
        $this->assertNotFalse($markerAt);
        $this->assertNotFalse($valueAt);
        $this->assertGreaterThan($markerAt, $valueAt);
    }
}
