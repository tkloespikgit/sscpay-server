<?php

namespace Tests\Feature\Filament;

use App\Filament\Observer\Resources\OrderResource\Pages\ViewOrder as ObserverViewOrder;
use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\GatewayWebhookReceipt;
use App\Models\Observer;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodConfigMap;
use App\Models\PaymentPayerSnapshot;
use App\Models\User;
use App\Services\PaymentMethodOwnershipService;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class OrderPayerDetailsTest extends TestCase
{
    use CreatesTestOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createMerchantAndApplication();
        Filament::setCurrentPanel('admin');
    }

    public function test_merchant_channel_owner_sees_stripe_checkout_and_billing_details_and_opens_only_the_requested_webhook(): void
    {
        $method = $this->makePaymentMethod('cards');
        $order = $this->paidOrder($method);
        $raw = "{\n  \"note\" : \"<script>raw-marker</script>\"\n}\n";
        $webhook = $this->receipt($order, $raw, ['event_type' => 'payment_intent.succeeded', 'extraction_status' => 'no_fields']);
        $session = $this->receipt($order, 'SECRET-SESSION-RESPONSE', ['lookup_component' => 'stripe_session']);
        $charge = $this->receipt($order, 'SECRET-CHARGE-RESPONSE', ['lookup_component' => 'stripe_charge']);
        $this->snapshot($session, ['provider_customer_id' => 'cus_buyer', 'checkout_email' => 'checkout@example.test']);
        $this->snapshot($charge, ['billing_email' => 'billing@example.test', 'billing_address' => ['line1' => '<img src=x> Billing Road']]);
        $viewer = $this->reader($this->merchant->id);
        Filament::setCurrentPanel('merchant');

        $page = Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])
            ->assertOk()->assertSee(__('admin.order.payer_details.section'))
            ->assertSee('john@example.com')->assertSee('cus_buyer')->assertSee('checkout@example.test')
            ->assertSee('billing@example.test')->assertSee('<img src=x> Billing Road')
            ->assertDontSeeHtml('<img src=x> Billing Road')->assertSee('payment_intent.succeeded')
            ->assertDontSee(['raw-marker', 'SECRET-SESSION-RESPONSE', 'SECRET-CHARGE-RESPONSE'], stripInitialData: false);

        $page->mountAction('viewPayerWebhook', ['receiptId' => (string) $webhook->id])
            ->assertOk()->assertActionMounted('viewPayerWebhook')->assertMountedActionModalSee($raw)
            ->assertMountedActionModalDontSeeHtml('<script>raw-marker</script>');
    }

    public function test_channel_owner_and_super_admin_can_see_paypal_wallet_identity_on_an_archived_channel(): void
    {
        $owner = $this->reader();
        $this->merchant->update(['owner_id' => $owner->id]);
        $method = $this->makePaymentMethod('paypal');
        $config = PaymentMethodConfigMap::create(['payment_config_tag' => 'paypal_rest', 'name' => 'PayPal', 'fields' => []]);
        $method->owner()->associate($owner);
        $method->update(['merchant_id' => null, 'config_map_id' => $config->id]);
        $order = $this->paidOrder($method);
        $record = $this->receipt($order, 'SECRET-PAYPAL-RESPONSE', ['provider' => 'paypal', 'lookup_component' => 'paypal_order']);
        $this->snapshot($record, ['payer_account_id' => 'PP-BUYER-ID', 'payer_email' => 'wallet@example.test',
            'billing_address' => ['address_line_1' => 'Cardholder Road', 'postal_code' => '54321']]);
        $method->delete();

        foreach ([$owner, User::factory()->create(['is_super_admin' => true, 'status' => true])] as $viewer) {
            Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])->assertOk()
                ->assertSee('PP-BUYER-ID')->assertSee('wallet@example.test')->assertSee('Cardholder Road')
                ->assertSee('54321')->assertDontSee('SECRET-PAYPAL-RESPONSE');
        }
    }

    #[TestWith(['assigned merchant'])]
    #[TestWith(['merchant manager'])]
    #[TestWith(['ownerless system method'])]
    public function test_order_access_without_channel_ownership_hides_payer_fields_and_direct_raw_requests(string $scenario): void
    {
        $method = $this->makePaymentMethod('restricted');
        $manager = $this->reader();
        $this->merchant->update(['owner_id' => $manager->id]);
        if ($scenario !== 'merchant manager') {
            $method->owner()->associate($scenario === 'assigned merchant' ? $manager : null);
            $method->update(['merchant_id' => null]);
            if ($scenario === 'assigned merchant') {
                $method->assignedMerchants()->attach($this->merchant);
            }
        }
        $viewer = $scenario === 'assigned merchant' ? $this->reader($this->merchant->id) : $manager;
        $viewer->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE);
        $order = $this->paidOrder($method);
        $receipt = $this->receipt($order, 'PRIVATE-RAW');
        $this->snapshot($receipt, ['billing_email' => 'hidden@example.test']);
        Filament::setCurrentPanel($viewer->merchant_id ? 'merchant' : 'admin');

        $page = Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertSee('john@example.com')->assertDontSee(__('admin.order.payer_details.section'))
            ->assertDontSee(['hidden@example.test', 'PRIVATE-RAW'], stripInitialData: false);

        $page->mountAction('viewPayerWebhook', ['receiptId' => $receipt->id])
            ->assertActionNotMounted()->assertDontSee('PRIVATE-RAW');
    }

    #[TestWith(['other order'])]
    #[TestWith(['other method'])]
    #[TestWith(['other payment attempt'])]
    #[TestWith(['other transaction'])]
    #[TestWith(['api lookup'])]
    #[TestWith(['invalid webhook'])]
    public function test_tampered_receipt_id_cannot_read_an_unrelated_or_unverified_webhook(string $kind): void
    {
        $method = $this->makePaymentMethod('cards');
        $order = $this->paidOrder($method);
        $this->receipt($order, 'ALLOWED-WEBHOOK');
        $other = $kind === 'other order' ? $this->paidOrder($method, 'OTHER') : $order;
        $attributes = match ($kind) {
            'api lookup' => ['lookup_component' => 'stripe_charge'],
            'invalid webhook' => ['verification_status' => 'invalid'],
            'other method' => ['payment_method_id' => $this->makePaymentMethod('other-method')->id],
            'other payment attempt' => ['gateway_reference' => strtolower($order->gatewayOrderReference())],
            'other transaction' => ['provider_transaction_id' => strtoupper($order->transaction_id)],
            default => [],
        };
        $rejected = $this->receipt($other, 'FORBIDDEN-RECEIPT', $attributes);
        $viewer = User::factory()->create(['is_super_admin' => true, 'status' => true]);

        $page = Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])->assertOk();
        $page->mountAction('viewPayerWebhook', ['receiptId' => $rejected->id])->assertNotFound();
        $this->assertStringNotContainsString('FORBIDDEN-RECEIPT', $page->html());
    }

    public function test_channel_owner_cannot_open_an_order_outside_their_existing_order_permissions(): void
    {
        $viewer = $this->reader();
        $method = $this->makePaymentMethod('cards');
        $method->owner()->associate($viewer);
        $method->update(['merchant_id' => null]);
        $order = $this->paidOrder($method);
        $this->receipt($order, 'PRIVATE-RAW');

        Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])->assertNotFound();
        $this->merchant->update(['owner_id' => $viewer->id]);
        $viewer->revokePermissionTo(Permissions::ORDERS_VIEW);
        Livewire::actingAs($viewer->fresh())->test(ViewOrder::class, ['record' => $order->id])->assertForbidden();
    }

    public function test_an_open_order_cannot_reveal_a_webhook_after_the_system_channel_is_transferred(): void
    {
        $owner = $this->reader();
        $this->merchant->update(['owner_id' => $owner->id]);
        $method = $this->makePaymentMethod('transferred-channel');
        $method->owner()->associate($owner);
        $method->update(['merchant_id' => null]);
        $order = $this->paidOrder($method);
        $receipt = $this->receipt($order, 'PROTECTED-TRANSFERRED-WEBHOOK');
        $this->snapshot($receipt, ['billing_email' => 'past-owner@example.test']);
        $page = Livewire::actingAs($owner)->test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertSee('past-owner@example.test')->assertDontSee('PROTECTED-TRANSFERRED-WEBHOOK')
            ->mountAction('viewPayerWebhook', ['receiptId' => $receipt->id])
            ->assertMountedActionModalSee('PROTECTED-TRANSFERRED-WEBHOOK')->unmountAction();

        $admin = User::factory()->create(['is_super_admin' => true, 'status' => true]);
        app(PaymentMethodOwnershipService::class)->changeOwner($method, $admin, $this->reader()->id);

        $page->mountAction('viewPayerWebhook', ['receiptId' => $receipt->id])
            ->assertActionNotMounted()->assertDontSee('PROTECTED-TRANSFERRED-WEBHOOK')
            ->assertDontSee('past-owner@example.test');
    }

    public function test_a_legacy_order_requires_one_unambiguous_channel_bound_to_its_receipts(): void
    {
        $method = $this->makePaymentMethod('old-channel');
        $otherMethod = $this->makePaymentMethod('other-channel');
        $order = $this->paidOrder($method);
        $receipt = $this->receipt($order, 'LEGACY-RAW');
        $this->snapshot($receipt, ['billing_email' => 'legacy@example.test']);
        $order->update(['payment_method_id' => null]);
        $method->delete();
        $viewer = $this->reader($this->merchant->id);
        Filament::setCurrentPanel('merchant');

        Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])
            ->assertOk()->assertSee('legacy@example.test');

        $this->receipt($order, 'AMBIGUOUS-RAW', ['payment_method_id' => $otherMethod->id]);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertDontSee(__('admin.order.payer_details.section'))->assertDontSee('legacy@example.test')
            ->mountAction('viewPayerWebhook', ['receiptId' => $receipt->id])->assertActionNotMounted();
    }

    public function test_a_receipt_with_only_unrequested_fields_shows_the_empty_state_and_still_opens_its_webhook(): void
    {
        $order = $this->paidOrder($this->makePaymentMethod('cards'));
        $webhook = $this->receipt($order, 'VERIFIED-RAW', ['event_type' => 'payment_intent.succeeded']);
        $this->snapshot($webhook, ['provider_charge_id' => 'ch_only', 'payer_name' => 'Name-only buyer']);
        $viewer = $this->reader($this->merchant->id);
        Filament::setCurrentPanel('merchant');

        Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertSee(__('admin.order.payer_details.no_details'))->assertSee('payment_intent.succeeded')
            ->assertDontSee('Name-only buyer')->assertDontSee('VERIFIED-RAW')
            ->mountAction('viewPayerWebhook', ['receiptId' => $webhook->id])
            ->assertMountedActionModalSee('VERIFIED-RAW');
    }

    public function test_webhooks_page_independently_from_the_payer_snapshot_and_load_only_the_opened_body(): void
    {
        $this->freezeTime();
        $order = $this->paidOrder($this->makePaymentMethod('paginated'));
        $oldest = $this->receipt($order, 'OLDEST-PRIVATE-BODY', ['provider_event_id' => 'evt_oldest_only']);
        for ($i = 1; $i <= 10; $i++) {
            $this->receipt($order, "PRIVATE-BODY-{$i}", ['provider_event_id' => "evt_recent_{$i}_only"]);
        }
        $charge = $this->receipt($order, 'QUERY-PRIVATE-BODY', ['lookup_component' => 'stripe_charge']);
        $this->snapshot($charge, ['billing_email' => 'current-snapshot@example.test']);
        $viewer = $this->reader($this->merchant->id);
        Filament::setCurrentPanel('merchant');

        $page = Livewire::actingAs($viewer)->test(ViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertSee('current-snapshot@example.test')->assertSee('evt_recent_10_only')->assertDontSee('evt_oldest_only')
            ->assertSee(__('filament::components/pagination.actions.next.label'))
            ->assertDontSee(['OLDEST-PRIVATE-BODY', 'PRIVATE-BODY-10', 'QUERY-PRIVATE-BODY'], stripInitialData: false);

        $page->call('nextPage', 'payerWebhooksPage')->assertOk()
            ->assertSee('current-snapshot@example.test')->assertSee('evt_oldest_only')->assertDontSee('evt_recent_10_only')
            ->assertSee(__('filament::components/pagination.actions.previous.label'))
            ->assertDontSee(['OLDEST-PRIVATE-BODY', 'PRIVATE-BODY-10', 'QUERY-PRIVATE-BODY'], stripInitialData: false)
            ->mountAction('viewPayerWebhook', ['receiptId' => (string) $oldest->id])
            ->assertMountedActionModalSee('OLDEST-PRIVATE-BODY')
            ->assertMountedActionModalDontSee(['PRIVATE-BODY-10', 'QUERY-PRIVATE-BODY']);
    }

    public function test_observer_view_of_an_assigned_channel_cannot_show_payer_data_or_open_the_raw_action(): void
    {
        $method = $this->makePaymentMethod('cards');
        $order = $this->paidOrder($method);
        $webhook = $this->receipt($order, 'PRIVATE-RAW');
        $this->snapshot($webhook, ['billing_email' => 'hidden@example.test']);
        $observer = Observer::create(['name' => 'Observer', 'email' => 'obs@example.test', 'password' => bcrypt('test'),
            'status' => true, 'amount_display_ratio' => '50.00']);
        $observer->paymentMethods()->attach($method);
        $this->actingAs($observer, 'observer');
        Filament::setCurrentPanel('observer');

        Livewire::test(ObserverViewOrder::class, ['record' => $order->id])->assertOk()
            ->assertDontSee(__('admin.order.payer_details.section'))->assertDontSee('hidden@example.test')
            ->assertActionDoesNotExist('viewPayerWebhook')->assertDontSee('PRIVATE-RAW');
    }

    private function reader(?int $merchantId = null): User
    {
        $viewer = User::factory()->create(['is_super_admin' => false, 'merchant_id' => $merchantId, 'status' => true]);
        $viewer->givePermissionTo(Permissions::ORDERS_VIEW);

        return $viewer;
    }

    private function paidOrder(PaymentMethod $method, string $reference = 'PAYER'): Order
    {
        return $this->makeOrder($reference, 'MERCHANT-'.$reference, [
            'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'status' => 'paid', 'paid_at' => now(), 'transaction_id' => 'txn_'.$reference,
        ]);
    }

    private function receipt(Order $order, string $raw, array $attributes = []): GatewayWebhookReceipt
    {
        $isLookup = isset($attributes['lookup_component']);

        return GatewayWebhookReceipt::create($attributes + [
            'merchant_id' => $order->merchant_id, 'order_id' => $order->id, 'payment_method_id' => $order->payment_method_id,
            'gateway_reference' => $order->gatewayOrderReference(), 'provider_transaction_id' => $order->transaction_id,
            'provider' => 'stripe', 'livemode' => true, 'provider_order_id' => 'provider_'.$order->id,
            'gateway_method' => ($attributes['provider'] ?? 'stripe') === 'paypal' ? 'paypal_rest' : 'stripe',
            'delivery_id' => (string) Str::uuid(), 'source_site' => 'https://shop.example.com',
            'source_type' => $isLookup ? 'api_lookup' : 'webhook', 'body_format' => 'raw_bytes',
            'body_encrypted' => $raw, 'body_sha256' => hash('sha256', $raw, true), 'delivery_hash' => hash('sha256', $raw),
            'payment_confirmed' => true, 'verification_status' => $isLookup ? 'authenticated' : 'verified',
            'extraction_status' => 'extracted', 'observed_at' => now(), 'received_at' => now(),
        ]);
    }

    private function snapshot(GatewayWebhookReceipt $receipt, array $values): void
    {
        PaymentPayerSnapshot::create($values + $receipt->only([
            'merchant_id', 'order_id', 'payment_method_id', 'gateway_reference', 'provider_transaction_id',
            'provider', 'provider_order_id', 'livemode', 'observed_at',
        ]) + ['receipt_id' => $receipt->id, 'field_sources' => [], 'paid_at' => now(), 'parser_version' => 1]);
    }
}
