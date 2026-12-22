<?php

namespace Tests\Feature;

use App\Events\DesignatedOrderCreated;
use App\Events\PaymentLinkCreationFailed;
use App\Models\CombinedOrder;
use App\Models\Order;
use App\Support\SignatureCanonicalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;

class OrderShippingAddressTest extends TestCase
{
    use CreatesCombinedPayments;
    use RefreshDatabase;

    private const SINGLE = ['subtotal' => '100.00', 'amount' => '100.00'];

    private const ADDRESS = ['line1' => '123 Example St', 'city' => 'Anchorage'];

    public static function validAddresses(): array
    {
        return [
            'US omitted postal code' => [['country' => 'US', 'state' => 'AK'], 'AK', null],
            'CA null zip' => [['country' => 'ca', 'state' => 'on', 'zip' => null], 'ON', null],
            'US empty zip' => [['country' => 'US', 'state' => 'MA', 'zip' => ''], 'MA', null],
            'CA blank alias' => [['country' => 'CA', 'state' => 'BC', 'postal_code' => '   '], 'BC', null],
            'US leading zero' => [['country' => 'US', 'state' => 'MA', 'zip' => '02108'], 'MA', '02108'],
            'signed ZIP+4 alias' => [['country' => 'us', 'state' => 'ak', 'postal_code' => '99504-0932'], 'AK', '99504-0932'],
            'US ZIP+4 is independent of the state' => [['country' => 'US', 'state' => 'IL', 'postal_code' => '99504-0932'], 'IL', '99504-0932'],
            'Canadian postal code is independent of the province' => [['country' => 'CA', 'state' => 'BC', 'zip' => 'M5V 2T6'], 'BC', 'M5V 2T6'],
            'canonical zip wins' => [['country' => 'US', 'state' => 'AK', 'zip' => '995040932', 'postal_code' => '60601'], 'AK', '99504-0932'],
            'empty zip uses alias' => [['country' => 'ca', 'state' => 'on', 'zip' => '', 'postal_code' => 'k1a0b1'], 'ON', 'K1A 0B1'],
            'Canadian territory' => [['country' => 'CA', 'state' => 'NU', 'zip' => 'X0A 0H0'], 'NU', 'X0A 0H0'],
            'military' => [['country' => 'US', 'state' => 'AE', 'zip' => '09012'], 'AE', '09012'],
            'optional elsewhere' => [['country' => 'DE'], null, null],
            'alias elsewhere' => [['country' => 'GB', 'postal_code' => 'SW1A 1AA'], null, 'SW1A 1AA'],
        ];
    }

    #[DataProvider('validAddresses')]
    public function test_signed_address_is_saved_and_forwarded_to_both_gateway_addresses(array $fields, ?string $state, ?string $zip): void
    {
        $this->setupCombinedPayments();
        $this->combinedMethod();
        $this->fakeCombinedGateway();

        $this->createCombined(self::SINGLE + ['shipping_address' => self::ADDRESS + $fields])->assertOk();

        $order = Order::sole();
        $country = strtoupper($fields['country']);
        $this->assertSame($country, $order->shipping_country);
        $this->assertSame($state, $order->shipping_state);
        $this->assertSame($zip, $order->shipping_zip);
        Http::assertSent(fn (Request $request): bool => $request['shipping_address']['country'] === $country
            && $request['shipping_address']['state'] === $state && $request['shipping_address']['zip'] === $zip
            && $request['shipping_address'] === $request['billing_address']);
    }

    public static function invalidAddresses(): array
    {
        return [
            'US missing both' => [['country' => 'US'], ['state' => 'state']],
            'CA missing both' => [['country' => 'ca', 'state' => null, 'postal_code' => ''], ['state' => 'state']],
            'nonempty zip takes precedence' => [['country' => 'US', 'state' => 'AK', 'zip' => '0', 'postal_code' => '99504'], ['zip' => 'zip']],
            'blank zip with invalid alias' => [['country' => 'CA', 'state' => 'ON', 'zip' => '', 'postal_code' => 'K1A'], ['postal_code' => 'zip']],
            'US invalid state' => [['country' => 'US', 'state' => 'ZZ', 'zip' => '99504'], ['state' => 'state']],
            'Canadian invalid province' => [['country' => 'CA', 'state' => 'CA', 'zip' => 'K1A 0B1'], ['state' => 'state']],
            'partial extension' => [['country' => 'US', 'state' => 'AK', 'postal_code' => '99504-093'], ['postal_code' => 'zip']],
            'wrong type' => [['country' => 'US', 'state' => ['AK'], 'zip' => 99504], ['state' => 'state', 'zip' => 'zip']],
            'Canadian excluded letter' => [['country' => 'CA', 'state' => 'ON', 'zip' => 'K1D 0B1'], ['zip' => 'zip']],
            'Canadian invalid pattern' => [['country' => 'CA', 'state' => 'ON', 'postal_code' => '12345'], ['postal_code' => 'zip']],
        ];
    }

    #[DataProvider('invalidAddresses')]
    public function test_invalid_address_returns_422_before_routing_or_creating_any_order(array $fields, array $expectedErrors): void
    {
        $this->app->setLocale('zh_CN');
        $this->setupCombinedPayments();
        $method = $this->combinedMethod();
        $method->forceFill(['consecutive_failed_times' => 2])->save();
        Event::fake([DesignatedOrderCreated::class, PaymentLinkCreationFailed::class]);

        $response = $this->createCombined(self::SINGLE + [
            'payment_method_key' => $method->method_code,
            'shipping_address' => self::ADDRESS + $fields,
        ]);

        $errors = [];
        foreach ($expectedErrors as $field => $reason) {
            $errors['shipping_address.'.$field] = [__('shipping_address.'.strtoupper($fields['country']).'.'.$reason)];
        }
        $response->assertUnprocessable()->assertExactJson(['code' => 422, 'msg' => reset($errors)[0], 'errors' => $errors]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('combined_orders', 0);
        $this->assertSame(2, $method->refresh()->consecutive_failed_times);
        Event::assertNotDispatched(DesignatedOrderCreated::class);
        Event::assertNotDispatched(PaymentLinkCreationFailed::class);
        Http::assertNothingSent();
    }

    public function test_a_combined_order_can_be_corrected_after_422_without_reserving_the_merchant_number(): void
    {
        $this->setupCombinedPayments();
        $this->combinedMethod();
        $address = self::ADDRESS + ['country' => 'US', 'state' => 'IL'];

        $this->createCombined(['shipping_address' => $address + ['zip' => '99504-093']])
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_address.zip');
        $this->assertDatabaseCount('combined_orders', 0);
        $this->createCombined(['shipping_address' => $address + ['postal_code' => '99504-0932']])->assertOk();

        $this->assertSame('99504-0932', CombinedOrder::sole()->order_snapshot['shipping_zip']);
        Http::assertNothingSent();
    }

    public function test_combined_api_payment_can_create_a_child_without_a_postal_code(): void
    {
        $this->setupCombinedPayments();
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined(['shipping_address' => self::ADDRESS + ['country' => 'CA', 'state' => 'ON']])->assertOk();
        $parent = CombinedOrder::sole();
        $quote = $this->postJson($parent->pay_url.'/quote')->assertOk()->json('data.quote');

        $this->postJson($parent->pay_url.'/pay', ['quote_id' => $quote['id']])->assertOk();

        $this->assertNull($parent->order_snapshot['shipping_zip']);
        $this->assertNull(Order::sole()->shipping_zip);
        Http::assertSent(fn (Request $request): bool => $request['shipping_address']['zip'] === null);
    }

    public function test_422_prevents_an_unsigned_query_string_from_supplying_the_address(): void
    {
        $this->setupCombinedPayments();
        $body = $this->combinedCreationBody(self::SINGLE);
        unset($body['shipping_address']);

        $this->signedCombinedRequest('/api/order/create?'.http_build_query([
            'shipping_address' => self::ADDRESS + ['country' => 'US', 'state' => 'AK', 'postal_code' => '99504'],
        ]), $body)->assertUnprocessable()->assertJsonValidationErrors('shipping_address.country');

        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_invalid_saved_combined_address_stops_payment_before_creating_a_child(): void
    {
        $this->setupCombinedPayments();
        $method = $this->combinedMethod();
        $method->forceFill(['consecutive_failed_times' => 2])->save();
        $this->createCombined()->assertOk();
        $parent = CombinedOrder::sole();
        $parent->update(['order_snapshot' => array_replace($parent->order_snapshot, ['shipping_zip' => '0210'])]);
        $quote = $this->postJson($parent->pay_url.'/quote')->assertOk()->json('data.quote');

        $this->postJson($parent->pay_url.'/pay', ['quote_id' => $quote['id']])
            ->assertUnprocessable()
            ->assertJsonPath('msg', __('shipping_address.saved', [], 'en'))
            ->assertJsonValidationErrors(['shipping_address', 'shipping_address.zip']);

        $this->assertDatabaseCount('orders', 0);
        $this->assertNull($parent->refresh()->current_order_id);
        $this->assertSame(2, $method->refresh()->consecutive_failed_times);
        Http::assertNothingSent();
    }

    public function test_the_postal_alias_is_verified_before_normalizing_the_signed_body(): void
    {
        $this->setupCombinedPayments();
        $body = $this->combinedCreationBody(self::SINGLE + ['shipping_address' => self::ADDRESS + [
            'country' => 'US', 'state' => 'AK', 'postal_code' => '99504-0932',
        ]]);
        $timestamp = (string) now()->timestamp;
        $nonce = (string) Str::uuid();
        $body['sign'] = SignatureCanonicalizer::sign($this->application->app_id, $timestamp, $nonce, $body, $this->application->api_key);
        $body['shipping_address']['postal_code'] = '99504-0933';

        $this->withHeaders(['App-ID' => $this->application->app_id, 'Timestamp' => $timestamp, 'X-Nonce' => $nonce])
            ->postJson('/api/order/create', $body)->assertUnauthorized();

        $this->assertDatabaseCount('orders', 0);
        Http::assertNothingSent();
    }

    public function test_retry_keeps_the_original_api_address_without_a_postal_code(): void
    {
        $this->setupCombinedPayments();
        $method = $this->combinedMethod();
        $this->fakeCombinedGateway();
        $order = $this->makeOrder('LEGACY', 'COMBINE-001', [
            'payment_group_id' => $this->group->id, 'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'shipping_state' => 'AK', 'shipping_zip' => null,
        ]);

        $this->createCombined(self::SINGLE)->assertOk();

        $this->assertTrue($order->is(Order::sole()));
        $this->assertNull($order->refresh()->shipping_zip);
        Http::assertSent(fn (Request $request): bool => $request['shipping_address']['state'] === 'AK'
            && $request['shipping_address']['zip'] === null);
    }

    public function test_422_stops_a_retry_with_an_invalid_saved_zip_without_changing_the_original_order(): void
    {
        $this->setupCombinedPayments();
        $method = $this->combinedMethod();
        $method->forceFill(['consecutive_failed_times' => 2])->save();
        $order = $this->makeOrder('LEGACY', 'COMBINE-001', [
            'payment_group_id' => $this->group->id, 'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'shipping_state' => 'AK', 'shipping_zip' => '9950',
        ]);

        $this->createCombined(self::SINGLE + ['shipping_address' => self::ADDRESS + [
            'country' => 'US', 'state' => 'AK', 'zip' => '99504',
        ]])->assertUnprocessable()->assertJsonPath('msg', __('shipping_address.saved'))
            ->assertJsonValidationErrors(['shipping_address', 'shipping_address.zip']);

        $this->assertDatabaseCount('orders', 1);
        $this->assertSame('9950', $order->refresh()->shipping_zip);
        $this->assertSame(2, $method->refresh()->consecutive_failed_times);
        Http::assertNothingSent();
    }
}
