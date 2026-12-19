<?php

namespace Tests\Feature;

use App\Events\OrderStatusChanged;
use App\Exceptions\BalanceOperationException;
use App\Models\GatewayWebhookReceipt;
use App\Models\Merchant;
use App\Models\MerchantBalanceTransaction;
use App\Models\MerchantFundFreeze;
use App\Models\MerchantWithdrawal;
use App\Models\Order;
use App\Models\OrderDisputeEvent;
use App\Models\OrderDisputeEventReply;
use App\Models\OrderSettlement;
use App\Models\PaymentMethod;
use App\Models\PaymentPayerSnapshot;
use App\Models\User;
use App\Services\BalanceService;
use App\Services\CombinedReceiptReconciliationService;
use App\Services\CombinedReceiptService;
use App\Services\CryptoWalletAccessService;
use App\Services\CryptoWalletImportService;
use App\Services\GatewayPayerReceiptService;
use App\Services\GatewayRefundService;
use App\Services\OrderDisputeService;
use App\Support\Permissions;
use Closure;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\CreatesCombinedPayments;
use Tests\TestCase;
use Throwable;

class MySqlSettlementConcurrencyTest extends TestCase
{
    use CreatesCombinedPayments;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Requires an explicitly created, isolated MySQL test database.');
        }

        if (! function_exists('pcntl_fork') || ! function_exists('stream_socket_pair') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Requires process forking and local process sockets.');
        }

        $database = (string) config('database.connections.mysql.database');
        $this->assertTrue($this->app->environment('testing'));
        $this->assertSame('testing', getenv('APP_ENV'));
        $this->assertFalse($this->app->configurationIsCached());
        $this->assertSame('', (string) config('database.connections.mysql.url'));
        $this->assertSame('', getenv('DB_URL'));
        $this->assertSame('1', getenv('SSCPAY_ALLOW_MYSQL_CONCURRENCY'));
        $this->assertMatchesRegularExpression('/\Asscpay_test_[a-f0-9]{16}\z/', $database);
        $this->assertSame($database, getenv('SSCPAY_CONCURRENCY_DATABASE'));
        $this->assertSame($database, DB::selectOne('SELECT DATABASE() AS database_name')->database_name);

        $this->artisan('migrate:fresh', ['--force' => true, '--no-interaction' => true])->assertSuccessful();
        $this->travelTo(Carbon::parse('2026-10-16 12:00:00'));
        Http::preventStrayRequests();
        Event::fake([OrderStatusChanged::class]);
        Queue::fake();
    }

    public function test_concurrent_mainnet_wallet_imports_lock_all_five_bindings_to_a_single_merchant(): void
    {
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $other = Merchant::create(['name' => 'Other merchant', 'status' => true]);
        $operations = [];
        foreach ([$this->merchant, $this->merchant, $other, $other] as $merchant) {
            $operator = $this->walletOperator($merchant);
            $operations[] = function () use ($operator): array {
                try {
                    return $this->importWallet($operator);
                } catch (ValidationException $exception) {
                    if (isset($exception->errors()['selected'])) {
                        return [];
                    }
                    throw $exception;
                }
            };
        }

        $results = array_column($this->concurrently($operations), 'result');

        $this->assertCount(4, $results);
        $this->assertSame(array_column($results[0], 'payment_method_id'), array_column($results[1], 'payment_method_id'));
        $this->assertSame(array_column($results[2], 'payment_method_id'), array_column($results[3], 'payment_method_id'));
        $this->assertSame(['created' => 5, 'existing' => 5], collect($results)->collapse()->countBy('status')->sortKeys()->all());
        $this->assertDatabaseCount('crypto_wallet_bindings', 5);
        $this->assertDatabaseCount('payment_methods', 5);
        $this->assertSame(2, DB::table('crypto_wallet_imports')->where('result', 'rejected')->count());
        $winner = $results[0] ? $this->merchant : $other;
        $this->assertSame(5, DB::table('crypto_wallet_bindings as b')
            ->join('payment_methods as m', 'm.id', '=', 'b.payment_method_id')
            ->where('ownership_scope', 'merchant:'.$winner->id)->where('m.merchant_id', $winner->id)
            ->where('m.is_active', false)->count());
    }

    public function test_concurrent_device_pairing_redeems_a_wallet_code_only_once(): void
    {
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $origin = 'https://wallet.example.test';
        config(['app.url' => $origin]);
        $methods = $this->importWallet($this->walletOperator($this->merchant));
        $method = PaymentMethod::findOrFail($methods[0]['payment_method_id']);
        $actor = $this->walletOperator($this->merchant);
        $issued = app(CryptoWalletAccessService::class)->pair($actor, $method, $this->merchant->id,
            app(AppAuthentication::class)->getCurrentCode($actor, $actor->getAppAuthenticationSecret()));
        $code = json_decode($issued, true, flags: JSON_THROW_ON_ERROR)['code'];
        $exchange = function () use ($code, $origin): int {
            $key = sodium_crypto_sign_keypair();
            $path = '/wallet/v1/pair';
            $body = json_encode(['code' => $code, 'public_key' => base64_encode(sodium_crypto_sign_publickey($key))],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $time = (string) now()->timestamp;
            $nonce = bin2hex(random_bytes(16));
            $data = implode("\n", ['POST', $origin, $path, $time, $nonce, hash('sha256', $body), hash('sha256', '')]);

            return $this->call('POST', $origin.$path, [], [], [], [
                'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
                'HTTP_X_WALLET_TIME' => $time, 'HTTP_X_WALLET_NONCE' => $nonce,
                'HTTP_X_WALLET_SIGNATURE' => base64_encode(sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($key))),
            ], $body)->getStatusCode();
        };

        $results = $this->concurrently([$exchange, $exchange, $exchange]);

        $this->assertEqualsCanonicalizing([200, 401, 401], array_column($results, 'result'));
        $this->assertDatabaseCount('crypto_wallet_devices', 1);
        $this->assertDatabaseHas('crypto_wallet_devices', ['code_hash' => null, 'revoked_at' => null, 'actor_id' => $actor->id]);
        $this->assertSame(1, DB::table('crypto_wallet_access_logs')->where('operation', 'pair')->count());
    }

    private function walletOperator(Merchant $merchant): User
    {
        $actor = User::factory()->create(['merchant_id' => $merchant->id, 'is_super_admin' => false, 'status' => true]);
        $actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT, Permissions::CRYPTO_WALLET_PAIR);
        $actor->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());

        return $actor;
    }

    /** @return list<array<string,string|int>> */
    private function importWallet(User $actor): array
    {
        $imports = app(CryptoWalletImportService::class);
        $preview = $imports->preview($actor, file_get_contents(base_path('wallet/test/fixtures/mainnet.json')));

        return $imports->import($actor, $preview, [
            'merchant_id' => $actor->merchant_id, 'prefix' => 'Test', 'selected' => array_keys($preview['templates']),
            'mfa_code' => app(AppAuthentication::class)->getCurrentCode($actor, $actor->getAppAuthenticationSecret()),
        ]);
    }

    public function test_concurrent_credit_for_one_order_creates_one_credit_and_one_settlement(): void
    {
        $this->createMerchantAndApplication();
        $order = $this->paidOrder('duplicate-credit');
        $orderId = $order->id;
        $credit = static fn (): bool => app(BalanceService::class)->creditForPaidOrder(Order::findOrFail($orderId)) !== null;

        $results = $this->concurrently([$credit, $credit, $credit, $credit]);

        $this->assertSame(4, count(array_filter($results, static fn (array $result): bool => $result['status'] === 'completed')));
        $this->assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['result'] === true)));
        $this->assertSame('95.00', $this->merchant->refresh()->balance);
        $this->assertSame('95.00', $this->merchant->pending_settlement_balance);
        $this->assertSame('0.00', $this->merchant->availableBalance());
        $this->assertSame(1, MerchantBalanceTransaction::where('type', MerchantBalanceTransaction::TYPE_ORDER_PAID)->count());
        $this->assertSame(1, OrderSettlement::where('order_id', $orderId)->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_concurrent_tail_confirmations_and_statement_redeliveries_credit_only_once(bool $hasPendingChild): void
    {
        $this->setupCombinedPayments();
        $parent = $this->combinedParent([
            'amount' => '200.00', 'original_amount' => '200.00', 'converted_amount' => '200.00',
            'paid_amount' => '100.00', 'paid_converted_amount' => '100.00', 'remaining_amount' => '100.00',
            'remaining_converted_amount' => '100.00', 'status' => 'partially_paid', 'version' => 1,
            'next_sequence' => 2, 'notify_url' => 'https://shop.example.com/notify', 'webhook_version' => 2,
        ]);
        $this->makeOrder('FIRST', $parent->merchant_order_no.'-S001', [
            'combined_order_id' => $parent->id, 'combined_sequence' => 1, 'status' => 'paid', 'paid_at' => now(),
        ]);
        if ($hasPendingChild) {
            $pending = $this->makeOrder('LAST', $parent->merchant_order_no.'-S002', [
                'combined_order_id' => $parent->id, 'combined_sequence' => 2, 'status' => 'pending',
                'payment_method_id' => $this->combinedMethod()->id, 'pay_url' => 'https://pay.example.com/old',
            ]);
            $parent->update(['current_order_id' => $pending->id, 'next_sequence' => 3]);
            Http::fake(['*/order-query*' => Http::response(['code' => 0, 'data' => [
                's_order_id' => 'LAST', 'status' => 'pending', 'amount' => '100.00', 'currency' => 'USD',
            ]])]);
        }
        $fields = [(string) $parent->merchant_id, 'BANK-42', 'USD', '100.00', '97.00'];
        $import = static fn (): string => app(CombinedReceiptReconciliationService::class)->importRow($fields);
        $operations = [];
        $auth = app(AppAuthentication::class);
        for ($i = 0; $i < 2; $i++) {
            $actor = User::factory()->create(['merchant_id' => $parent->merchant_id, 'is_super_admin' => false]);
            $actor->givePermissionTo([Permissions::COMBINED_ORDERS_VIEW, Permissions::COMBINED_ORDERS_CONFIRM]);
            $actor->saveAppAuthenticationSecret($auth->generateSecret());
            $operations[] = static fn (): int => app(CombinedReceiptService::class)->confirm($actor, $parent, [
                'source' => 'platform', 'reference' => 'BANK-42', 'reason' => 'Wire transfer', 'version' => 1,
                'mfa_code' => $auth->getCurrentCode($actor, $actor->getAppAuthenticationSecret()),
            ])->id;
            $operations[] = $import;
        }

        $results = $this->concurrently($operations);

        $this->assertEqualsCanonicalizing(['completed', 'rejected'], [$results[0]['status'], $results[2]['status']]);
        $this->assertSame('paid', $parent->refresh()->status);
        $this->assertSame(2, $parent->version);
        $this->assertNotNull($parent->receipt()->sole()->reconciled_at);
        $this->assertSame('97.00', $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('combined_receipt_statements', 1);
        $this->assertDatabaseCount('order_notification_attempts', 1);
        $this->assertDatabaseCount('orders', $hasPendingChild ? 3 : 2);
        if ($hasPendingChild) {
            $this->assertSame('cancelled', $pending->refresh()->status);
            $this->assertNull($pending->pay_url);
            $this->assertSame($pending->id, $parent->receipt->original_order_id);
        }
        $this->assertSame(1, MerchantBalanceTransaction::where('type', 'order_paid')->count());
    }

    public function test_concurrent_refund_redeliveries_post_one_fee_each_and_cap_principal(): void
    {
        $this->createMerchantAndApplication();
        $order = $this->paidOrder('concurrent-refunds');
        $order->update(['payment_method_id' => $this->makePaymentMethod('stripe')->id,
            'refund_fee_snapshot' => '2.00', 'transaction_id' => 'pi_concurrent']);
        app(BalanceService::class)->creditForPaidOrder($order);
        $payload = ['event' => 'payment_refund', 'status' => 'succeeded', 's_order_id' => $order->order_no,
            'payment_method' => 'stripe', 'livemode' => true, 'payment_reference' => 'pi_concurrent',
            'currency' => 'USD', 'amount' => '50.00', 'refunded_at' => '2026-11-25T10:00:00Z'];
        $calls = [];
        foreach (['re_A', 're_B', 're_A', 're_B'] as $refundId) {
            $calls[] = static fn (): string => app(GatewayRefundService::class)->receive($payload + ['refund_id' => $refundId])->status;
        }
        $results = $this->concurrently($calls);
        $this->assertSame(['booked', 'booked', 'booked', 'booked'], array_column($results, 'result'));
        $this->assertSame('100.00', $order->refresh()->refunded_amount);
        $this->assertSame('-4.00', $this->merchant->refresh()->balance);
        $this->assertDatabaseCount('order_refunds', 2);
        $this->assertSame(2, $order->balanceTransactions()->where('type', 'refund_fee')->count());
    }

    public function test_concurrent_payer_receipts_and_redelivery_keep_two_source_snapshots_and_one_credit(): void
    {
        $this->createMerchantAndApplication();
        $method = $this->makePaymentMethod('stripe');
        $order = $this->paidOrder('payer-receipts');
        $order->update(['payment_method_id' => $method->id, 'payment_method' => $method->method_code,
            'transaction_id' => 'pi_concurrent', 'pay_url' => $method->domain.'/payment/'.$order->gatewayOrderReference()]);
        app(BalanceService::class)->creditForPaidOrder($order);
        $settlementId = OrderSettlement::where('order_id', $order->id)->sole()->id;
        $creditId = $order->balanceTransactions()->sole()->id;
        $balances = $this->merchant->refresh()->only(['balance', 'pending_settlement_balance', 'frozen_balance']);
        $status = $order->refresh()->status;

        $session = ['id' => 'evt_concurrent', 'type' => 'checkout.session.completed', 'livemode' => true,
            'data' => ['object' => ['object' => 'checkout.session', 'id' => 'cs_live_concurrent', 'livemode' => true,
                'payment_intent' => 'pi_concurrent', 'payment_status' => 'paid', 'customer_details' => ['email' => 'checkout@example.test']]]];
        $charge = ['object' => 'charge', 'id' => 'ch_concurrent', 'payment_intent' => 'pi_concurrent', 'livemode' => true,
            'paid' => true, 'captured' => true, 'status' => 'succeeded', 'billing_details' => ['email' => 'billing@example.test']];
        $wire = ['provider' => 'stripe', 's_order_id' => $order->gatewayOrderReference(), 'payment_method' => 'stripe',
            'payment_confirmed' => true, 'livemode' => true, 'transaction_id' => 'pi_concurrent',
            'provider_order_id' => 'cs_live_concurrent', 'captured_at' => now()->toIso8601String()];
        $packets = [];
        foreach ([
            [$session, ['source' => 'webhook', 'verification' => 'verified', 'event_id' => 'evt_concurrent', 'event_type' => 'checkout.session.completed']],
            [$charge, ['source' => 'query', 'verification' => 'authenticated', 'lookup_component' => 'stripe_charge']],
        ] as [$object, $source]) {
            $body = json_encode($object, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $packets[] = $wire + $source + ['delivery_id' => (string) Str::uuid(),
                'raw_body_base64' => base64_encode($body), 'body_sha256' => hash('sha256', $body)];
        }
        $calls = [];
        foreach ([$packets[0], $packets[1], $packets[0]] as $packet) {
            $calls[] = static function () use ($method, $packet): void {
                app(GatewayPayerReceiptService::class)->receive(PaymentMethod::findOrFail($method->id), $packet);
            };
        }

        $results = $this->concurrently($calls);

        $this->assertSame(['completed', 'completed', 'completed'], array_column($results, 'status'));
        $this->assertDatabaseCount('gateway_webhook_receipts', 2);
        $this->assertDatabaseCount('payment_payer_snapshots', 2);
        foreach ($packets as $packet) {
            $receipt = GatewayWebhookReceipt::where('delivery_id', $packet['delivery_id'])->sole();
            $this->assertSame(base64_decode($packet['raw_body_base64'], true), $receipt->body_encrypted);
            $this->assertSame('extracted', $receipt->extraction_status);
            $snapshot = PaymentPayerSnapshot::where('receipt_id', $receipt->id)->sole();
            $this->assertSame($order->id, $snapshot->order_id);
            if ($packet['source'] === 'webhook') {
                $this->assertSame('checkout@example.test', $snapshot->checkout_email);
            } else {
                $this->assertSame('billing@example.test', $snapshot->billing_email);
            }
        }
        $this->assertSame($status, $order->refresh()->status);
        $this->assertSame($balances, $this->merchant->refresh()->only(array_keys($balances)));
        $this->assertSame($creditId, $order->balanceTransactions()->sole()->id);
        $this->assertSame($settlementId, OrderSettlement::where('order_id', $order->id)->sole()->id);
    }

    public function test_concurrent_withdrawals_cannot_exceed_the_merchants_available_balance(): void
    {
        $this->createMerchantAndApplication();
        $this->merchant->update(['balance' => '100.00']);
        $operator = User::factory()->create(['merchant_id' => $this->merchant->id]);
        $merchantId = $this->merchant->id;
        $operatorId = $operator->id;
        $withdraw = static fn (): int => app(BalanceService::class)->requestWithdrawal(
            Merchant::findOrFail($merchantId),
            '80.00',
            User::findOrFail($operatorId),
        )->id;

        $results = $this->concurrently([$withdraw, $withdraw]);

        $this->assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['status'] === 'completed')));
        $this->assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['status'] === 'rejected')));
        $this->assertSame(1, MerchantWithdrawal::where('status', MerchantWithdrawal::STATUS_PENDING)->count());
        $this->assertSame('80.00', (string) MerchantWithdrawal::sum('amount'));
        $this->assertSame('100.00', $this->merchant->refresh()->balance);
        $this->assertSame('80.00', $this->merchant->pending_withdrawal_balance);
        $this->assertSame('20.00', $this->merchant->availableBalance());
    }

    public function test_concurrent_refund_and_settlement_cannot_restore_refunded_funds(): void
    {
        $this->createMerchantAndApplication();
        $order = $this->paidOrder('refund-and-settlement');
        $operator = User::factory()->create(['merchant_id' => $this->merchant->id]);
        app(BalanceService::class)->creditForPaidOrder($order);
        $this->travel(2)->days();
        $orderId = $order->id;
        $operatorId = $operator->id;
        $settlementId = OrderSettlement::where('order_id', $orderId)->sole()->id;

        $results = $this->concurrently([
            static fn (): bool => app(BalanceService::class)->settleOrder(OrderSettlement::findOrFail($settlementId)),
            static fn (): int => app(BalanceService::class)->refund(Order::findOrFail($orderId), '100.00', User::findOrFail($operatorId))->id,
        ]);

        $this->assertSame(['completed', 'completed'], array_column($results, 'status'));
        $this->assertSame('refunded', $order->refresh()->status);
        $this->assertSame('100.00', $order->refunded_amount);
        $this->assertSame('0.00', $this->merchant->refresh()->balance);
        $this->assertSame('0.00', $this->merchant->pending_settlement_balance);
        $this->assertSame('0.00', $this->merchant->frozen_balance);
        $this->assertSame('0.00', $this->merchant->availableBalance());
        $this->assertSame(1, MerchantBalanceTransaction::where('type', MerchantBalanceTransaction::TYPE_REFUND)->count());
        $this->assertSame(0, MerchantFundFreeze::where('status', MerchantFundFreeze::STATUS_FROZEN)->count());

        $this->assertFalse(app(BalanceService::class)->settleOrder(OrderSettlement::findOrFail($settlementId)));
        $this->assertSame('0.00', $this->merchant->refresh()->balance);
        $this->assertSame('0.00', $this->merchant->frozen_balance);
    }

    #[TestWith(['3.00', '-3.00', 1, '100.00', '0.00'])]
    #[TestWith(['0.00', '0.00', 0, '100.00', '0.00'])]
    #[TestWith(['3.00', '-3.00', 1, '40.00', '-55.00'])]
    #[TestWith(['0.00', '0.00', 0, '40.00', '-55.00'])]
    public function test_concurrent_refund_to_chargeback_conversions_only_record_one_fee(string $fee, string $expectedBalance, int $expectedFeeEntries, string $refundAmount, string $expectedPrincipal): void
    {
        $this->createMerchantAndApplication();
        $order = $this->paidOrder('refund-conversion');
        $order->update(['chargeback_fee_snapshot' => $fee]);
        $operator = User::factory()->create(['merchant_id' => $this->merchant->id]);
        app(BalanceService::class)->creditForPaidOrder($order);
        app(BalanceService::class)->refund($order, $refundAmount, $operator);
        $orderId = $order->id;
        $operatorId = $operator->id;
        $convert = static function () use ($orderId, $operatorId): void {
            app(BalanceService::class)->chargeback(
                Order::findOrFail($orderId), User::findOrFail($operatorId), 'Concurrent refund conversion',
            );
        };

        $results = $this->concurrently([$convert, $convert, $convert, $convert]);

        $this->assertSame(1, count(array_filter($results, static fn (array $result): bool => $result['status'] === 'completed')));
        $this->assertSame(3, count(array_filter($results, static fn (array $result): bool => $result['status'] === 'rejected')));
        $this->assertSame('chargeback', $order->refresh()->status);
        $this->assertSame($refundAmount, $order->refunded_amount);
        $this->assertSame($expectedBalance, $this->merchant->refresh()->balance);
        $this->assertSame('0.00', $this->merchant->pending_settlement_balance);
        $this->assertSame('0.00', $this->merchant->frozen_balance);
        $this->assertSame($expectedBalance, $this->merchant->availableBalance());
        $this->assertSame($expectedPrincipal, MerchantBalanceTransaction::where('type', MerchantBalanceTransaction::TYPE_CHARGEBACK)->sole()->amount);
        $this->assertSame($expectedFeeEntries, MerchantBalanceTransaction::where('type', MerchantBalanceTransaction::TYPE_CHARGEBACK_FEE)->count());
    }

    public function test_concurrent_additional_refund_and_partial_refund_conversion_never_deduct_principal_twice(): void
    {
        $this->createMerchantAndApplication();
        $order = $this->paidOrder('refund-races-conversion');
        $order->update(['chargeback_fee_snapshot' => '3.00']);
        $operator = User::factory()->create(['merchant_id' => $this->merchant->id]);
        app(BalanceService::class)->creditForPaidOrder($order);
        app(BalanceService::class)->refund($order, '40.00', $operator);
        $orderId = $order->id;
        $operatorId = $operator->id;

        $results = $this->concurrently([
            static fn (): int => app(BalanceService::class)->refund(Order::findOrFail($orderId), '20.00', User::findOrFail($operatorId))->id,
            static function () use ($orderId, $operatorId): void {
                app(BalanceService::class)->chargeback(Order::findOrFail($orderId), User::findOrFail($operatorId), 'Confirmed remaining principal');
            },
        ]);

        $this->assertSame('completed', $results[1]['status']);
        $this->assertSame('chargeback', $order->refresh()->status);
        $this->assertSame('-3.00', $this->merchant->refresh()->balance);
        $this->assertSame('0.00', $this->merchant->pending_settlement_balance);
        $principal = '0.00';
        foreach (MerchantBalanceTransaction::whereIn('type', [MerchantBalanceTransaction::TYPE_REFUND, MerchantBalanceTransaction::TYPE_CHARGEBACK])->get() as $transaction) {
            $principal = bcadd($principal, $transaction->amount, 2);
        }
        $this->assertSame('-95.00', $principal);
        $this->assertSame(1, MerchantBalanceTransaction::where('type', MerchantBalanceTransaction::TYPE_CHARGEBACK)->count());
        $this->assertSame(1, MerchantBalanceTransaction::where('type', MerchantBalanceTransaction::TYPE_CHARGEBACK_FEE)->count());
    }

    public function test_concurrent_dispute_replies_and_closure_complete_without_reverse_locking(): void
    {
        $this->createMerchantAndApplication();
        $order = $this->paidOrder('dispute-and-reply');
        $operator = User::factory()->create(['merchant_id' => $this->merchant->id]);
        app(BalanceService::class)->creditForPaidOrder($order);
        $operatorId = $operator->id;

        for ($round = 0; $round < 3; $round++) {
            $event = app(BalanceService::class)->freezeForDisputeEvent($order->refresh(), $operator, [
                'event_no' => 'concurrent-dispute-'.$round,
                'reason' => 'Concurrent dispute lifecycle',
                'images' => [],
                'final_action' => 'refund',
                'deadline_value' => 3,
                'deadline_unit' => 'days',
                'deadline_hours' => 72,
            ]);
            $eventId = $event->id;

            $results = $this->concurrently([
                static fn (): int => app(OrderDisputeService::class)->reply(
                    OrderDisputeEvent::findOrFail($eventId),
                    User::findOrFail($operatorId),
                    ['content' => '<p>Reply received before closure</p>', 'images' => []],
                )->id,
                static fn (): bool => app(OrderDisputeService::class)->closeManually(
                    OrderDisputeEvent::findOrFail($eventId),
                    User::findOrFail($operatorId),
                ),
            ]);

            $this->assertContains($results[0]['status'], ['completed', 'rejected']);
            $this->assertSame('completed', $results[1]['status']);
            $this->assertTrue($results[1]['result']);
            $this->assertSame(OrderDisputeEvent::STATUS_CLOSED, $event->refresh()->status);
            $this->assertSame($results[0]['status'] === 'completed' ? 1 : 0, OrderDisputeEventReply::where('order_dispute_event_id', $eventId)->count());
            $this->assertSame('pending_settlement', $order->refresh()->status);
            $this->assertSame('0.00', $this->merchant->refresh()->frozen_balance);
            $this->assertSame('95.00', $this->merchant->balance);
        }
    }

    /**
     * @param  list<Closure(): mixed>  $operations
     * @return list<array{status: string, result?: mixed, exception?: class-string<Throwable>}>
     */
    private function concurrently(array $operations): array
    {
        DB::disconnect();
        $workers = [];
        $results = [];

        try {
            foreach ($operations as $operation) {
                $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

                if ($sockets === false) {
                    throw new RuntimeException('Unable to create process barrier.');
                }

                [$parentSocket, $childSocket] = $sockets;
                $pid = pcntl_fork();

                if ($pid === -1) {
                    throw new RuntimeException('Unable to fork concurrency worker.');
                }

                if ($pid === 0) {
                    fclose($parentSocket);

                    foreach ($workers as $worker) {
                        fclose($worker['socket']);
                    }

                    DB::purge();
                    fwrite($childSocket, "ready\n");
                    fgets($childSocket);

                    try {
                        $result = ['status' => 'completed', 'result' => $operation()];
                    } catch (BalanceOperationException) {
                        $result = ['status' => 'rejected'];
                    } catch (Throwable $exception) {
                        $result = ['status' => 'error', 'exception' => $exception::class];
                    }

                    DB::disconnect();
                    fwrite($childSocket, json_encode($result, JSON_THROW_ON_ERROR)."\n");
                    fclose($childSocket);
                    exit(0);
                }

                fclose($childSocket);
                stream_set_timeout($parentSocket, 20);
                $workers[] = ['pid' => $pid, 'socket' => $parentSocket];
            }

            foreach ($workers as $worker) {
                $this->assertSame("ready\n", fgets($worker['socket']));
            }

            foreach ($workers as $worker) {
                fwrite($worker['socket'], "go\n");
            }

            foreach ($workers as $worker) {
                $line = fgets($worker['socket']);
                $this->assertIsString($line, 'Concurrency worker timed out or exited without a result.');
                $result = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $this->assertNotSame('error', $result['status'], $result['exception'] ?? 'Unexpected worker error.');
                $results[] = $result;
            }

            return $results;
        } finally {
            foreach ($workers as $worker) {
                fclose($worker['socket']);
                $finished = pcntl_waitpid($worker['pid'], $status, WNOHANG);

                if ($finished === 0) {
                    posix_kill($worker['pid'], SIGKILL);
                    pcntl_waitpid($worker['pid'], $status);
                }
            }

            DB::purge();
        }
    }

    private function paidOrder(string $suffix): Order
    {
        return $this->makeOrder('mysql-'.$suffix, 'merchant-'.$suffix, [
            'status' => 'paid',
            'paid_at' => now(),
            'settlement_amount' => '95.00',
            'settlement_mode' => 'immediate',
            'settlement_days' => 1,
            'reserve_percent' => '10.0000',
            'reserve_days' => 7,
            'refund_fee_snapshot' => '0.00',
            'chargeback_fee_snapshot' => '0.00',
        ]);
    }
}
