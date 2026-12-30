<?php

namespace Tests\Feature;

use App\Models\CombinedOrder;
use App\Models\Order;
use App\Models\OrderNotificationAttempt;
use App\Support\SignatureCanonicalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class OrderAutoDiscountApiTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    private const SMALL_ORDER = ['amount' => '0.02', 'subtotal' => '0.02'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setupCombinedPayments();
        $this->combinedMethod();
    }

    public static function discountSelections(): array
    {
        return [
            'omitted, enabled' => [true, [], '0.01'],
            'omitted, disabled' => [false, [], '0.00'],
            'null inherits' => [true, ['auto_discount' => null], '0.01'],
            'empty string inherits' => [true, ['auto_discount' => ''], '0.01'],
            'blank string inherits' => [false, ['auto_discount' => '   '], '0.00'],
            'boolean true' => [false, ['auto_discount' => true], '0.01'],
            'integer one' => [false, ['auto_discount' => 1], '0.01'],
            'string one' => [false, ['auto_discount' => '1'], '0.01'],
            'boolean false' => [true, ['auto_discount' => false], '0.00'],
            'integer zero' => [true, ['auto_discount' => 0], '0.00'],
            'string zero' => [true, ['auto_discount' => '0'], '0.00'],
        ];
    }

    #[DataProvider('discountSelections')]
    public function test_signed_switch_overrides_the_default_only_for_this_order(bool $default, array $fields, string $discount): void
    {
        $this->application->update(['is_auto_discount_enabled' => $default]);
        $this->fakeCombinedGateway();

        $this->createCombined(self::SMALL_ORDER + $fields)->assertOk();

        $order = Order::sole();
        $this->assertSame($discount, $order->auto_discount);
        $this->assertSame($default, $this->application->fresh()->is_auto_discount_enabled);
    }

    public function test_query_parameters_cannot_enable_a_discount_and_legacy_responses_stay_unchanged(): void
    {
        $this->fakeCombinedGateway();
        $body = $this->combinedCreationBody(self::SMALL_ORDER);

        $this->signedCombinedRequest('/api/order/create?auto_discount=1&auto_discount_enabled=1', $body)
            ->assertOk()->assertJsonMissingPath('data.original_amount')->assertJsonMissingPath('data.auto_discount_amount')
            ->assertJsonMissingPath('data.amount');

        $this->assertSame('0.02', Order::sole()->amount);
    }

    public function test_invalid_auto_discount_returns_422_before_creating_a_payment(): void
    {
        $this->createCombined(['auto_discount' => 'false'])->assertUnprocessable()->assertJsonValidationErrors('auto_discount');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('combined_orders', 0);
        Http::assertNothingSent();
    }

    public function test_changing_the_discount_after_signing_returns_401(): void
    {
        $timestamp = (string) now()->timestamp;
        $nonce = (string) Str::uuid();
        $body = $this->combinedCreationBody(['auto_discount' => false]);
        $body['sign'] = SignatureCanonicalizer::sign($this->application->app_id, $timestamp, $nonce, $body, $this->application->api_key);
        $body['auto_discount'] = true;

        $this->withHeaders(['App-ID' => $this->application->app_id, 'Timestamp' => $timestamp, 'X-Nonce' => $nonce])
            ->postJson('/api/order/create', $body)->assertUnauthorized();

        $this->assertDatabaseCount('combined_orders', 0);
        Http::assertNothingSent();
    }

    public function test_single_order_creation_retry_and_query_report_the_first_discount(): void
    {
        $this->fakeCombinedGateway();
        $amounts = ['currency' => 'USD', 'original_amount' => '0.02', 'auto_discount_amount' => '0.01', 'amount' => '0.01'];
        $created = $this->createCombined(self::SMALL_ORDER + ['auto_discount' => true])
            ->assertOk()->assertJson(['data' => $amounts]);
        $number = $created->json('data.order_no');

        $this->createCombined(self::SMALL_ORDER + ['auto_discount' => false])
            ->assertOk()->assertJson(['data' => $amounts + ['order_no' => $number]]);
        $this->signedCombinedRequest('/api/order/query', ['order_no' => $number])
            ->assertOk()->assertJson(['data' => $amounts]);
        Http::assertSentCount(1);
    }

    public function test_combined_order_discounts_only_the_parent_and_notifies_the_same_amounts(): void
    {
        $this->fakeCombinedGateway();
        $created = $this->createCombined(['auto_discount' => true])->assertOk();
        $parent = CombinedOrder::sole();
        $this->assertNotSame('0.00', $parent->auto_discount);
        $this->assertArrayNotHasKey('auto_discount', $parent->order_snapshot);
        $amounts = [
            'original_amount' => '4000.00', 'auto_discount_amount' => $parent->auto_discount,
            'amount' => bcsub('4000.00', $parent->auto_discount, 2),
        ];
        $created->assertJson(['data' => $amounts]);
        $this->createCombined(['auto_discount' => false])->assertOk()->assertJson(['data' => $amounts]);

        $child = $this->payNextCombinedPart($parent, false);

        $this->assertSame('0.00', $child->auto_discount);
        $this->signedCombinedRequest('/api/order/query', ['order_no' => $parent->order_no])
            ->assertOk()->assertJson(['data' => $amounts]);
        $payload = OrderNotificationAttempt::sole()->request_payload;
        foreach ($amounts as $field => $value) {
            $this->assertSame($value, $payload[$field]);
        }
    }
}
