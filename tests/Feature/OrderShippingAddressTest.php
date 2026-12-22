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
use PHPUnit\Framework\Attributes\TestWith;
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
            'US arbitrary text' => [['country' => 'US', 'state' => 'AK', 'zip' => 'abC-123'], 'AK', 'abC-123'],
            'US partial extension' => [['country' => 'US', 'state' => 'AK', 'postal_code' => '99504-093'], 'AK', '99504-093'],
            'nonempty zip takes precedence' => [['country' => 'US', 'state' => 'AK', 'zip' => '0', 'postal_code' => '99504'], 'AK', '0'],
            'CA blank zip uses nonstandard alias' => [['country' => 'CA', 'state' => 'ON', 'zip' => '', 'postal_code' => 'k1a'], 'ON', 'k1a'],
            'CA formerly excluded letter' => [['country' => 'CA', 'state' => 'ON', 'zip' => 'K1D 0B1'], 'ON', 'K1D 0B1'],
            'CA numeric string' => [['country' => 'CA', 'state' => 'ON', 'postal_code' => '12345'], 'ON', '12345'],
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

    public static function invalidStates(): array
    {
        return [
            'US missing both' => [['country' => 'US']],
            'CA missing both' => [['country' => 'ca', 'state' => null, 'postal_code' => '']],
            'US invalid state' => [['country' => 'US', 'state' => 'ZZ', 'zip' => '123']],
            'Canadian invalid province' => [['country' => 'CA', 'state' => 'CA', 'zip' => 'K1A 0B1']],
            'wrong type' => [['country' => 'US', 'state' => ['AK']]],
        ];
    }

    #[DataProvider('invalidStates')]
    public function test_invalid_state_returns_422_before_routing_or_creating_any_order(array $fields): void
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

        $message = __('shipping_address.'.strtoupper($fields['country']).'.state');
        $response->assertUnprocessable()->assertExactJson([
            'code' => 422, 'msg' => $message, 'errors' => ['shipping_address.state' => [$message]],
        ]);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('combined_orders', 0);
        $this->assertSame(2, $method->refresh()->consecutive_failed_times);
        Event::assertNotDispatched(DesignatedOrderCreated::class);
        Event::assertNotDispatched(PaymentLinkCreationFailed::class);
        Http::assertNothingSent();
    }

    #[TestWith(['zip', 99504])]
    #[TestWith(['postal_code', ['99504']])]
    #[TestWith(['zip', '123456789012345678901'])]
    #[TestWith(['postal_code', '123456789012345678901'])]
    public function test_a_non_string_or_overlong_postal_code_returns_422_and_can_be_corrected(string $field, mixed $value): void
    {
        $this->setupCombinedPayments();
        $this->combinedMethod();
        $address = self::ADDRESS + ['country' => 'US', 'state' => 'IL'];

        $this->createCombined(['shipping_address' => $address + [$field => $value]])
            ->assertUnprocessable()->assertJsonValidationErrors('shipping_address.'.$field);
        $this->assertDatabaseCount('combined_orders', 0);
        $this->createCombined(['shipping_address' => $address + [$field => '12345678901234567890']])->assertOk();

        $this->assertSame('12345678901234567890', CombinedOrder::sole()->order_snapshot['shipping_zip']);
        Http::assertNothingSent();
    }

    #[TestWith([null])]
    #[TestWith(['v6b-1'])]
    public function test_combined_api_payment_passes_the_saved_postal_code_to_the_child(?string $zip): void
    {
        $this->setupCombinedPayments();
        $this->combinedMethod();
        $this->fakeCombinedGateway();
        $this->createCombined(['shipping_address' => self::ADDRESS + ['country' => 'CA', 'state' => 'ON', 'zip' => $zip]])->assertOk();
        $parent = CombinedOrder::sole();
        $quote = $this->postJson($parent->pay_url.'/quote')->assertOk()->json('data.quote');

        $this->postJson($parent->pay_url.'/pay', ['quote_id' => $quote['id']])->assertOk();

        $this->assertSame($zip, $parent->order_snapshot['shipping_zip']);
        $this->assertSame($zip, Order::sole()->shipping_zip);
        Http::assertSent(fn (Request $request): bool => $request['shipping_address']['zip'] === $zip);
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
        $parent->update(['order_snapshot' => array_replace($parent->order_snapshot, ['shipping_state' => 'ZZ'])]);
        $quote = $this->postJson($parent->pay_url.'/quote')->assertOk()->json('data.quote');

        $this->postJson($parent->pay_url.'/pay', ['quote_id' => $quote['id']])
            ->assertUnprocessable()
            ->assertJsonPath('msg', __('shipping_address.saved', [], 'en'))
            ->assertJsonValidationErrors(['shipping_address', 'shipping_address.state']);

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

    #[TestWith([null])]
    #[TestWith(['9950'])]
    public function test_retry_keeps_the_original_api_postal_code(?string $zip): void
    {
        $this->setupCombinedPayments();
        $method = $this->combinedMethod();
        $this->fakeCombinedGateway();
        $order = $this->makeOrder('LEGACY', 'COMBINE-001', [
            'payment_group_id' => $this->group->id, 'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'shipping_state' => 'AK', 'shipping_zip' => $zip,
        ]);

        $this->createCombined(self::SINGLE)->assertOk();

        $this->assertTrue($order->is(Order::sole()));
        $this->assertSame($zip, $order->refresh()->shipping_zip);
        Http::assertSent(fn (Request $request): bool => $request['shipping_address']['state'] === 'AK'
            && $request['shipping_address']['zip'] === $zip);
    }

    public function test_422_stops_a_retry_with_an_invalid_saved_state_without_changing_the_original_order(): void
    {
        $this->setupCombinedPayments();
        $method = $this->combinedMethod();
        $method->forceFill(['consecutive_failed_times' => 2])->save();
        $order = $this->makeOrder('LEGACY', 'COMBINE-001', [
            'payment_group_id' => $this->group->id, 'payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'shipping_state' => 'ZZ', 'shipping_zip' => '9950',
        ]);

        $this->createCombined(self::SINGLE + ['shipping_address' => self::ADDRESS + [
            'country' => 'US', 'state' => 'AK', 'zip' => '99504',
        ]])->assertUnprocessable()->assertJsonPath('msg', __('shipping_address.saved'))
            ->assertJsonValidationErrors(['shipping_address', 'shipping_address.state']);

        $this->assertDatabaseCount('orders', 1);
        $this->assertSame('ZZ', $order->refresh()->shipping_state);
        $this->assertSame('9950', $order->shipping_zip);
        $this->assertSame(2, $method->refresh()->consecutive_failed_times);
        Http::assertNothingSent();
    }
}
