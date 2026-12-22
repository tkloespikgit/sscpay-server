<?php

namespace Tests\Feature;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Models\CryptoPaymentRequest;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\CryptoAddressAllocationService;
use App\Services\CryptoPaymentRequestService;
use App\Services\CryptoWalletAccessService;
use App\Services\CryptoWalletImportService;
use App\Support\CryptoAmount;
use App\Support\CryptoNetworkPolicy;
use Carbon\CarbonImmutable;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class CryptoWalletSweepTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesTestOrders;
    use LazilyRefreshDatabase;

    private const ORIGIN = 'https://api.example.test';

    private const REPORT = '/wallet/v1/sweeps';

    private User $owner;

    private PaymentMethod $method;

    private string $key;

    #[TestWith(['underpayment', '10000000000000001'])]
    #[TestWith(['overpayment', '60000000000000000'])]
    #[TestWith(['late_or_mismatched_transfer', '40800000000000000'])]
    public function test_reporting_a_sweep_keeps_the_review_order_and_balances_unchanged(string $reason, string $amount): void
    {
        $this->createWallet();
        $request = $this->prepare($this->merchant);
        $request->update(['status' => 'review', 'review_reason' => $reason]);
        $request->order->update(['status' => Order::STATUS_CRYPTO_REVIEW]);
        $token = $this->pair();
        $payload = $this->report($request, $amount);
        $before = $request->order->refresh()->getAttributes();
        $balance = $this->merchant->refresh()->balance;

        $this->signed(self::REPORT, $token, $payload)->assertOk()->assertExactJson(['recorded' => true]);

        $this->assertDatabaseHas('crypto_wallet_sweeps', [
            'merchant_id' => $this->merchant->id, 'order_id' => $request->order_id, 'crypto_address_id' => $request->crypto_address_id,
            'transaction_hash' => $payload['tx_hash'], 'amount_units' => $amount,
        ]);
        $this->assertSame($before, $request->order->refresh()->getAttributes());
        $this->assertSame($reason, $request->refresh()->review_reason);
        $this->assertNull($request->credited_at);
        $this->assertSame($balance, $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('crypto_asset_balances', 0);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertDatabaseCount('crypto_payment_resolutions', 0);
        $this->assertDatabaseCount('crypto_chain_events', 0);
        Http::assertNothingSent();
    }

    public function test_signed_sweep_requires_an_active_device_and_rejects_replay_or_tampering_with_401(): void
    {
        $this->createWallet();
        $request = $this->prepare($this->merchant);
        $token = $this->pair();
        $payload = $this->report($request);
        $nonce = bin2hex(random_bytes(16));
        $this->signed(self::REPORT, '', $payload)->assertUnauthorized();
        $this->signed(self::REPORT, $token, $payload, tamper: true)->assertUnauthorized();
        $this->assertDatabaseCount('crypto_wallet_sweeps', 0);
        $this->signed(self::REPORT, $token, $payload, $nonce)->assertOk();
        $this->signed(self::REPORT, $token, $payload, $nonce)->assertUnauthorized();
        $this->signed(self::REPORT, $token, $payload)->assertOk();
        $this->signed(self::REPORT, $token, array_replace($payload, ['amount_units' => '1']))->assertConflict();
        $this->signed(self::REPORT, $token, array_replace($payload, ['confirmed_at' => now()->utc()->subSecond()->format('Y-m-d\TH:i:s.v\Z')]))
            ->assertConflict();
        $this->pair();
        $this->signed(self::REPORT, $token, $payload)->assertUnauthorized();
        $this->assertDatabaseCount('crypto_wallet_sweeps', 1);
        $this->assertSame($payload['amount_units'], DB::table('crypto_wallet_sweeps')->sole()->amount_units);
    }

    public function test_invalid_reports_reject_extra_fields_and_inexact_amounts_with_400(): void
    {
        $this->createWallet();
        $request = $this->prepare($this->merchant);
        $token = $this->pair();
        $payload = $this->report($request);
        $this->signed(self::REPORT, $token, array_reverse($payload, true))->assertBadRequest();
        foreach ([
            ['merchant_id' => $this->merchant->id], ['order_id' => $request->order_id],
            ['address' => '<script>'], ['index' => 1], ['index' => '2'], ['tx_hash' => str_repeat('0', 64)],
            ['amount_units' => '0'], ['amount_units' => '2.5'], ['amount_units' => 123],
            ['amount_units' => bcadd(CryptoAmount::MAX_UNITS, '1', 0)],
            ['confirmed_at' => '2026-02-30T12:34:56.123Z'], ['confirmed_at' => '2025-01-01T00:00:00.000Z'],
            ['confirmed_at' => now()->utc()->addHour()->format('Y-m-d\TH:i:s.v\Z')],
        ] as $invalid) {
            $this->signed(self::REPORT, $token, array_replace($payload, $invalid))->assertBadRequest();
        }
        $this->assertDatabaseCount('crypto_wallet_sweeps', 0);
    }

    public function test_reports_are_limited_to_the_paired_merchant_or_current_channel_assignments_with_404(): void
    {
        $this->createWallet();
        $own = $this->prepare($this->merchant);
        $other = Merchant::create(['name' => 'Other merchant', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $foreign = $this->prepare($other);
        $single = $this->pair();
        $payload = $this->report($foreign);
        $this->signed(self::REPORT, $single, $payload)->assertNotFound();
        $this->signed(self::REPORT, $single, ['index' => $payload['index']] + $this->report($own))->assertNotFound();
        $this->assertDatabaseCount('crypto_wallet_sweeps', 0);

        $channel = $this->pair(channel: true);
        $this->signed(self::REPORT, $channel, $payload)->assertOk();
        $this->assertDatabaseHas('crypto_wallet_sweeps', ['merchant_id' => $other->id, 'order_id' => $foreign->order_id]);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'sweeps', 'merchant_id' => $other->id]);
        $this->method->assignedMerchants()->detach($other->id);
        $this->signed(self::REPORT, $channel, $payload)->assertNotFound();
        $this->signed(self::REPORT, $channel, $this->report($own))->assertOk();
        $this->assertDatabaseCount('crypto_wallet_sweeps', 2);
    }

    #[TestWith(['expired'])]
    #[TestWith([Order::STATUS_CRYPTO_REVIEW])]
    public function test_order_details_show_each_distinct_sweep_after_a_top_up_only_on_the_correct_order(string $status): void
    {
        $this->createWallet();
        $request = $this->prepare($this->merchant);
        $other = $this->prepare($this->merchant);
        $request->order->update(['status' => $status]);
        $request->update($status === 'expired' ? ['status' => 'expired'] : ['status' => 'review', 'review_reason' => 'underpayment']);
        $order = $request->order->refresh()->getAttributes();
        $balance = $this->merchant->refresh()->balance;
        $token = $this->pair();
        $payload = $this->report($request);
        $time = now()->timezone(FilamentTimezone::get())->format('Y/m/d H:i:s');
        $this->signed(self::REPORT, $token, $payload)->assertOk();
        $this->travel(2)->minutes();
        $topUp = array_replace($this->report($request, '30799999999999999'), ['tx_hash' => str_repeat('b', 64)]);
        $topUpTime = now()->timezone(FilamentTimezone::get())->format('Y/m/d H:i:s');
        $this->signed(self::REPORT, $token, $topUp)->assertOk();
        $this->signed(self::REPORT, $token, $payload)->assertOk();
        $this->signed(self::REPORT, $token, $topUp)->assertOk();
        $this->assertDatabaseCount('crypto_wallet_sweeps', 2);
        $this->assertSame($order, $request->order->refresh()->getAttributes());
        $this->assertSame($balance, $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertDatabaseCount('crypto_asset_balances', 0);

        $this->actingAs($this->owner);
        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();
        app()->setLocale('zh_CN');
        Livewire::test(ViewOrder::class, ['record' => $request->order_id])->assertOk()
            ->assertSee('2 笔归集')->assertSee('归集记录')->assertSee('归集金额')->assertSee('归集时间')
            ->assertSee('0.010000000000000001 ETH')->assertSee($time)->assertSee('归集交易哈希')
            ->assertSee('0.030799999999999999 ETH')->assertSee($topUpTime)
            ->assertSeeInOrder([$topUp['tx_hash'], $payload['tx_hash']]);
        Livewire::test(ViewOrder::class, ['record' => $other->order_id])->assertOk()
            ->assertDontSee($payload['tx_hash'])->assertDontSee('归集记录');
    }

    private function createWallet(): void
    {
        Http::preventStrayRequests();
        $this->freezeTime();
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $this->setCryptoSettings([
            'app.wallet_base_url' => self::ORIGIN, 'crypto.quote_markup_percent' => '2',
            'crypto.quote_ttl_seconds' => '900', 'crypto.max_market_price_age_seconds' => '60',
            'crypto.mainnet_checkout_enabled' => true, 'crypto.mainnet_checkout.eth' => true,
            'crypto.evm_min_confirmations.ethereum-mainnet' => (string) CryptoNetworkPolicy::MINIMUM['ethereum-mainnet'],
        ]);
        $this->mockPlatformWalletRelease();
        $this->key = sodium_crypto_sign_keypair();
        $clock = \Mockery::mock(Google2FA::class)->makePartial();
        $clock->shouldReceive('getTimestamp')->andReturnUsing(fn (): int => intdiv(now()->timestamp, 30));
        $this->app->instance(Google2FA::class, $clock);
        $this->owner = User::factory()->create(['is_super_admin' => true, 'status' => true, 'merchant_id' => null]);
        $this->owner->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $imports = app(CryptoWalletImportService::class);
        $preview = $imports->preview($this->owner, file_get_contents(base_path('wallet/test/fixtures/mainnet.json')));
        $result = $imports->import($this->owner, $preview, [
            'merchant_id' => 'system', 'prefix' => 'Wallet', 'selected' => ['crypto_ethereum_eth'], 'mfa_code' => $this->code(),
        ]);
        $this->method = PaymentMethod::query()->findOrFail($result[0]['payment_method_id']);
        $this->method->update(['is_active' => true]);
        $this->method->assignedMerchants()->attach($this->merchant);
    }

    private function code(): string
    {
        $this->travel(31)->seconds();

        return app(AppAuthentication::class)->getCurrentCode($this->owner, $this->owner->getAppAuthenticationSecret());
    }

    private function prepare(Merchant $merchant): CryptoPaymentRequest
    {
        $number = bin2hex(random_bytes(12));
        $order = $this->makeOrder($number, $number, [
            'merchant_id' => $merchant->id, 'payment_type' => 'crypto', 'payment_method_id' => $this->method->id,
        ]);
        $allocation = app(CryptoAddressAllocationService::class)->allocate($merchant->id, $order->id, $this->method->id, $number);

        return app(CryptoPaymentRequestService::class)->prepare($merchant->id, $order->id, $this->method->id,
            $allocation->address, $allocation->publicAccount->fingerprint, $allocation->derivation_index, 100, '2500', CarbonImmutable::now(), $allocation->id);
    }

    private function pair(bool $channel = false): string
    {
        $access = app(CryptoWalletAccessService::class);
        $package = $channel
            ? $access->pairChannel($this->owner, $this->method, $this->code(), true)
            : $access->pair($this->owner, $this->method, $this->merchant->id, $this->code());
        $code = json_decode($package, true, flags: JSON_THROW_ON_ERROR)['code'];

        return $this->signed('/wallet/v1/pair', '', [
            'code' => $code, 'public_key' => base64_encode(sodium_crypto_sign_publickey($this->key)),
        ])->assertOk()->json('token');
    }

    /** @return array{index:int,address:string,tx_hash:string,amount_units:string,confirmed_at:string} */
    private function report(CryptoPaymentRequest $request, string $amount = '10000000000000001'): array
    {
        return [
            'index' => $request->cryptoAddress->derivation_index,
            'address' => $request->cryptoAddress->address,
            'tx_hash' => str_repeat('a', 64),
            'amount_units' => $amount,
            'confirmed_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
    }

    /** @param array<string,mixed> $payload */
    private function signed(string $uri, string $token, array $payload, ?string $nonce = null, bool $tamper = false): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $nonce ??= bin2hex(random_bytes(16));
        $time = now()->timestamp;
        $data = implode("\n", ['POST', self::ORIGIN, $uri, $time, $nonce, hash('sha256', $body), hash('sha256', $token)]);
        $signature = sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($this->key));
        if ($tamper) {
            $body = str_replace($payload['amount_units'], '99', $body);
        }

        return $this->call('POST', self::ORIGIN.$uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $token ? 'Bearer '.$token : null, 'HTTP_X_WALLET_TIME' => (string) $time,
            'HTTP_X_WALLET_NONCE' => $nonce, 'HTTP_X_WALLET_SIGNATURE' => base64_encode($signature),
        ], $body);
    }
}
