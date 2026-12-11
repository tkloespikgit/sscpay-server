<?php

namespace Tests\Feature;

use App\Models\CryptoAddressCheck;
use App\Models\CryptoAddressMonitor;
use App\Models\CryptoCheckout;
use App\Models\CryptoWebhookReceipt;
use App\Models\SystemConfig;
use App\Services\CryptoAddressMonitorService;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\CreatesCryptoMonitor;
use Tests\TestCase;

class CryptoAddressMonitorTest extends TestCase
{
    use CreatesCryptoMonitor;
    use RefreshDatabase;

    public function test_create_activates_one_subscription_and_ttl_covers_existing_quote_without_publishing_payment(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->fakeProvider($monitor);
        $service = app(CryptoAddressMonitorService::class);

        $this->assertTrue($service->synchronize($this->merchant->id, $monitor->id));
        $monitor->refresh();
        $expiry = $monitor->expires_at;
        $this->travel(1)->minutes();
        $same = $service->prepare($this->merchant->id, $monitor->crypto_payment_request_id);
        $this->assertTrue($service->synchronize($this->merchant->id, $same->id));

        $this->assertSame($monitor->id, $same->id);
        $this->assertSame('active', $monitor->refresh()->status);
        $this->assertSame('alert-1', $monitor->subscription_id);
        $this->assertSame('2026-11-11 12:15:00', $expiry->toDateTimeString());
        $this->assertSame($expiry->toDateTimeString(), $monitor->expires_at->toDateTimeString());
        $this->assertSame('preparing', $monitor->paymentRequest->status);
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'GET' && parse_url($r->url(), PHP_URL_PATH) === '/v4/subscription');
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r['type'] === 'ADDRESS_EVENT'
            && $r['attr']['chain'] === 'ethereum-sepolia' && $r->hasHeader('x-api-key', 'test-testnet-credential'));
    }

    public function test_creation_uncertainty_is_reconciled_without_a_second_post(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->fakeProvider($monitor, true);

        $this->assertTrue(app(CryptoAddressMonitorService::class)->synchronize($this->merchant->id, $monitor->id));

        $this->assertSame('active', $monitor->refresh()->status);
        Http::assertSentCount(5);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => $r->method() === 'POST'));
    }

    #[DataProvider('recoverableCreateStates')]
    public function test_existing_remote_alert_is_adopted_before_creating_a_new_one(string $status): void
    {
        $monitor = $this->createCryptoMonitor();
        $monitor->update(['first_create_pending' => false, 'status' => $status]);
        $this->fakeProvider($monitor, false, true);

        $this->assertTrue(app(CryptoAddressMonitorService::class)->synchronize($this->merchant->id, $monitor->id));

        $this->assertSame('alert-1', $monitor->refresh()->subscription_id);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
    }

    public static function recoverableCreateStates(): array
    {
        return ['legacy preparing' => ['preparing'], 'worker stopped after POST' => ['creating'], 'prior error' => ['error']];
    }

    public function test_worker_recovery_adopts_a_remote_subscription_after_the_create_response_is_lost(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->fakeProvider($monitor, stopAfterCreate: true);
        $service = app(CryptoAddressMonitorService::class);
        try {
            $service->synchronize($monitor->merchant_id, $monitor->id);
            $this->fail('Expected worker interruption before the remote ID was saved.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Worker interrupted after remote creation.', $exception->getMessage());
        }

        $this->assertFalse($monitor->refresh()->first_create_pending);
        $this->assertNull($monitor->subscription_id);
        $this->assertTrue($service->synchronize($monitor->merchant_id, $monitor->id));
        $this->assertSame('alert-1', $monitor->refresh()->subscription_id);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && parse_url($r->url(), PHP_URL_PATH) === '/v4/subscription');
    }

    public function test_attempted_monitor_cannot_be_marked_for_another_first_create(): void
    {
        $monitor = $this->createCryptoMonitor();
        $monitor->update(['first_create_pending' => false]);
        $this->expectException(LogicException::class);
        try {
            $monitor->update(['first_create_pending' => true]);
        } finally {
            $this->assertFalse($monitor->fresh()->first_create_pending);
        }
    }

    public function test_waiting_for_shared_hmac_configuration_preserves_the_unattempted_monitor(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->fakeProvider($monitor);
        Sleep::fake(syncWithCarbon: true);
        $lock = Cache::lock('crypto:tatum:subscription-hmac:'.$monitor->credential_fingerprint.':lock', 30);
        $this->assertTrue($lock->get());
        $service = app(CryptoAddressMonitorService::class);

        try {
            $service->synchronize($monitor->merchant_id, $monitor->id);
            $this->fail('Expected contention on the HMAC configuration lock.');
        } catch (LockTimeoutException) {
            $this->assertTrue($monitor->refresh()->first_create_pending);
            $this->assertSame('preparing', $monitor->status);
            $this->assertSame(0, $monitor->attempts);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
        $this->assertTrue($service->synchronize($monitor->merchant_id, $monitor->id));
        $this->assertSame('active', $monitor->fresh()->status);
    }

    #[DataProvider('exhaustedCheckoutSubscriptions')]
    public function test_maintenance_after_checkout_exhaustion_preserves_existing_monitoring(
        string $quoteStatus, bool $remoteExists, string $monitorStatus, int $creates, int $hmacUpdates
    ): void {
        $monitor = $this->createCryptoMonitor(['status' => $quoteStatus]);
        $request = $monitor->paymentRequest;
        $checkout = CryptoCheckout::factory()->create([
            ...$request->only(['merchant_id', 'order_id', 'payment_method_id']), 'current_request_id' => $request->id,
            'status' => 'failed', 'error_code' => 'preparation_exhausted', 'preparation_failures' => 4, 'next_attempt_at' => null,
        ]);
        $monitor->update(['status' => 'error', 'last_error_code' => 'create_result_uncertain']);
        $this->fakeProvider($monitor, alreadyExists: $remoteExists);

        $this->artisan('crypto:maintain-subscriptions')->assertSuccessful();
        $this->artisan('crypto:maintain-subscriptions')->assertSuccessful();

        $this->assertSame($monitorStatus, $monitor->fresh()->status);
        $this->assertSame('failed', $checkout->fresh()->status);
        $this->assertCount($creates, Http::recorded(fn (Request $r): bool => $r->method() === 'POST'));
        $this->assertCount($hmacUpdates, Http::recorded(fn (Request $r): bool => $r->method() === 'PUT'));
        $this->assertDatabaseCount('crypto_address_checks', $monitorStatus === 'cold' ? 2 : 0);
    }

    public static function exhaustedCheckoutSubscriptions(): array
    {
        return [
            'unpublished, confirmed absent' => ['preparing', false, 'cold', 0, 0],
            'unpublished, remote create succeeded' => ['preparing', true, 'active', 0, 1],
            'previously published, still payable' => ['ready', false, 'active', 1, 1],
        ];
    }

    public function test_bitcoin_alias_recovers_existing_identity_error_without_creating_another_subscription(): void
    {
        $monitor = $this->createCryptoMonitor(['network' => 'bitcoin-testnet', 'asset' => 'BTC', 'decimals' => 8],
            ['network' => 'bitcoin-testnet', 'address' => 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn']);
        $monitor->update(['status' => 'error', 'subscription_id' => 'alert-1', 'last_error_code' => 'remote_identity_mismatch']);
        $this->fakeProvider($monitor, alreadyExists: true, alertOverrides: ['chain' => 'bitcoin-testnet', 'attr' => ['chain' => 'BTC']]);
        $service = app(CryptoAddressMonitorService::class);

        $this->assertTrue($service->synchronize($monitor->merchant_id, $monitor->id));
        $expiry = $monitor->fresh()->expires_at;
        $this->assertTrue($service->checkActive($monitor->merchant_id, $monitor->id));

        $this->assertSame('active', $monitor->fresh()->status);
        $this->assertNull($monitor->fresh()->last_error_code);
        $this->assertSame('alert-1', $monitor->fresh()->subscription_id);
        $this->assertTrue($monitor->fresh()->expires_at->equalTo($expiry));
        $this->assertDatabaseCount('crypto_address_monitors', 1);
        $this->assertDatabaseCount('crypto_addresses', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    public function test_expired_bitcoin_alias_subscription_is_safely_cancelled_using_canonical_network_identity(): void
    {
        $monitor = $this->createCryptoMonitor(['network' => 'bitcoin-testnet', 'asset' => 'BTC', 'decimals' => 8],
            ['network' => 'bitcoin-testnet', 'address' => 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn']);
        $this->activateFixture($monitor);
        $this->travel(16)->minutes();
        $this->fakeProvider($monitor, alreadyExists: true, alertOverrides: ['chain' => 'bitcoin-testnet', 'attr' => ['chain' => 'BTC']]);

        $this->assertTrue(app(CryptoAddressMonitorService::class)->synchronize($monitor->merchant_id, $monitor->id));

        $this->assertSame('cold', $monitor->fresh()->status);
        $this->assertNotNull($monitor->fresh()->cancelled_at);
        $this->assertSame('alert-1', $monitor->fresh()->subscription_id);
        $this->assertDatabaseCount('crypto_address_checks', 2);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && parse_url($request->url(), PHP_URL_PATH) === '/v4/subscription/alert-1' && $request['type'] === 'testnet');
    }

    public function test_expiry_cancels_without_continuous_history_and_schedules_only_two_order_checks(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor);
        $this->travel(16)->minutes();
        $this->fakeProvider($monitor, false, true);
        $service = app(CryptoAddressMonitorService::class);
        $this->assertTrue($service->synchronize($this->merchant->id, $monitor->id));
        $this->assertTrue($service->synchronize($this->merchant->id, $monitor->id));
        $this->assertSame('cold', $monitor->refresh()->status);
        $this->assertDatabaseCount('crypto_address_checks', 2);
        $checks = CryptoAddressCheck::query()->orderBy('due_at')->get();
        $this->assertTrue($checks[0]->due_at->equalTo($monitor->cancelled_at->addHours(72)));
        $this->assertTrue($checks[1]->due_at->equalTo($monitor->cancelled_at->addHours(168)));
        Http::assertSentCount(2);
    }

    #[DataProvider('absentMonitorIds')]
    public function test_unpayable_quote_stops_retrying_after_remote_absence_and_keeps_both_late_payment_checks(?string $id): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->travel(16)->minutes();
        $monitor->update(['status' => 'error', 'subscription_id' => $id, 'last_error_code' => 'quote_not_payable']);
        $this->fakeProvider($monitor);

        $this->artisan('crypto:maintain-subscriptions')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('crypto:maintain-subscriptions')->assertSuccessful();

        $this->assertSame('cold', $monitor->refresh()->status);
        $this->assertNull($monitor->next_attempt_at);
        $this->assertSame($id, $monitor->subscription_id);
        $checks = CryptoAddressCheck::query()->where('order_id', $monitor->paymentRequest->order_id)->orderBy('due_at')->get();
        $this->assertSame(['day3', 'day7'], $checks->pluck('kind')->all());
        $this->assertTrue($checks[0]->due_at->equalTo($monitor->cancelled_at->addDays(3)));
        $this->assertTrue($checks[1]->due_at->equalTo($monitor->cancelled_at->addDays(7)));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET');
    }

    public static function absentMonitorIds(): array
    {
        return ['no local ID' => [null], 'previously recorded ID' => ['alert-1']];
    }

    public function test_paid_order_recovers_and_safely_cancels_its_paused_remote_alert(): void
    {
        $monitor = $this->createCryptoMonitor();
        $monitor->paymentRequest->order->update(['paid_at' => now()]);
        $this->fakeProvider($monitor, alreadyExists: true, alertOverrides: ['paused' => true]);

        $this->artisan('crypto:maintain-subscriptions')->assertSuccessful();

        $this->assertSame('cold', $monitor->refresh()->status);
        $this->assertSame('alert-1', $monitor->subscription_id);
        $this->assertDatabaseCount('crypto_address_checks', 2);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
            && parse_url($request->url(), PHP_URL_PATH) === '/v4/subscription/alert-1');
    }

    public function test_remote_list_conflicting_with_the_callback_identity_cannot_prove_absence(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->travel(16)->minutes();
        $this->fakeProvider($monitor, alreadyExists: true, alertOverrides: ['attr' => ['chain' => 'ethereum-mainnet']]);

        $this->assertFalse(app(CryptoAddressMonitorService::class)->synchronize($monitor->merchant_id, $monitor->id));

        $this->assertSame('error', $monitor->refresh()->status);
        $this->assertNotNull($monitor->next_attempt_at);
        $this->assertNull($monitor->cancelled_at);
        $this->assertDatabaseCount('crypto_address_checks', 0);
        Http::assertSentCount(1);
    }

    public function test_inconclusive_lookup_of_an_expired_quote_is_retried_only_after_its_cooldown(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->travel(16)->minutes();
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription?*' => Http::sequence()
            ->push('{}')->push(['data' => []])]);
        $service = app(CryptoAddressMonitorService::class);

        $this->assertFalse($service->synchronize($monitor->merchant_id, $monitor->id));
        $this->assertFalse($service->synchronize($monitor->merchant_id, $monitor->id));
        $this->assertSame('error', $monitor->refresh()->status);
        $this->assertSame(1, $monitor->attempts);
        $this->assertDatabaseCount('crypto_address_checks', 0);
        Http::assertSentCount(1);

        $this->travelTo($monitor->next_attempt_at);
        $this->assertTrue($service->synchronize($monitor->merchant_id, $monitor->id));
        $this->assertSame('cold', $monitor->fresh()->status);
        $this->assertDatabaseCount('crypto_address_checks', 2);
        Http::assertSentCount(2);
    }

    public function test_unhealthy_active_subscription_backs_off_until_a_healthy_remote_read(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor);
        $alert = $this->alertData($monitor);
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription/alert-1*' => Http::sequence()
            ->push(['errorCode' => 'access.denied'], 403)->push([...$alert, 'paused' => true])->push($alert)]);
        $service = app(CryptoAddressMonitorService::class);

        try {
            $service->checkActive($monitor->merchant_id, $monitor->id);
            $this->fail('A failed provider read should be reported to the caller.');
        } catch (DomainException $exception) {
            $this->assertSame(403, $exception->getCode());
        }
        $this->assertSame('provider_failure', $monitor->refresh()->last_error_code);
        $this->assertFalse($service->checkActive($monitor->merchant_id, $monitor->id));
        Http::assertSentCount(1);

        $this->travelTo($monitor->next_attempt_at);
        $this->assertFalse($service->checkActive($monitor->merchant_id, $monitor->id));
        $this->assertSame('remote_identity_mismatch', $monitor->refresh()->last_error_code);
        $this->assertFalse($service->synchronize($monitor->merchant_id, $monitor->id));
        $this->assertFalse($service->checkActive($monitor->merchant_id, $monitor->id));
        Http::assertSentCount(2);

        $this->travelTo($monitor->next_attempt_at);
        $this->assertTrue($service->checkActive($monitor->merchant_id, $monitor->id));
        $this->assertNull($monitor->refresh()->last_error_code);
        $this->assertNull($monitor->next_attempt_at);
        $this->assertSame('active', $monitor->status);
        Http::assertSentCount(3);
    }

    public function test_disabling_history_keeps_subscription_even_with_recent_takeover_proof(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor);
        $this->travel(16)->minutes();
        $this->coverHistory($monitor);
        $this->setCryptoSettings(['crypto.history_enabled' => false]);
        Http::preventStrayRequests();

        $this->assertFalse(app(CryptoAddressMonitorService::class)->synchronize($this->merchant->id, $monitor->id));

        $this->assertSame('active', $monitor->fresh()->status);
        $this->assertSame('history_scanner_disabled', $monitor->fresh()->last_error_code);
        Http::assertNothingSent();
    }

    public function test_expiry_cancels_and_preserves_subscription_identity_and_audit(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor);
        $this->travel(16)->minutes();
        $this->coverHistory($monitor);
        $this->fakeProvider($monitor, false, true);
        $service = app(CryptoAddressMonitorService::class);

        $this->assertTrue($service->synchronize($this->merchant->id, $monitor->id));
        $this->assertTrue($service->synchronize($this->merchant->id, $monitor->id));

        $this->assertSame('cold', $monitor->refresh()->status);
        $this->assertSame('alert-1', $monitor->subscription_id);
        $this->assertNotNull($monitor->cancelled_at);
        $this->assertDatabaseCount('crypto_addresses', 1);
        $this->assertDatabaseCount('crypto_address_monitors', 1);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE'
            && parse_url($r->url(), PHP_URL_PATH) === '/v4/subscription/alert-1' && $r['type'] === 'testnet');
    }

    #[DataProvider('blockingReceiptStates')]
    public function test_pending_receipt_remains_available_for_verification_after_cancellation(string $status): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor);
        $this->travel(16)->minutes();
        $this->coverHistory($monitor);
        CryptoWebhookReceipt::factory()->create([
            'merchant_id' => $this->merchant->id, 'crypto_address_monitor_id' => $monitor->id,
            'crypto_payment_request_id' => $monitor->crypto_payment_request_id,
            'status' => $status,
        ]);
        $this->fakeProvider($monitor, false, true);
        $this->assertTrue(app(CryptoAddressMonitorService::class)->synchronize($this->merchant->id, $monitor->id));
        $this->assertSame('cold', $monitor->refresh()->status);
        $this->assertSame($status, CryptoWebhookReceipt::query()->sole()->status);
        $this->assertDatabaseCount('crypto_address_checks', 2);
    }

    public static function blockingReceiptStates(): array
    {
        return ['pending' => ['pending'], 'confirming' => ['confirming'], 'manual review' => ['review']];
    }

    public function test_delete_failure_never_marks_local_subscription_as_cancelled(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor);
        $this->travel(16)->minutes();
        $this->coverHistory($monitor);
        $this->fakeProvider($monitor, false, true, true);

        $this->assertFalse(app(CryptoAddressMonitorService::class)->synchronize($this->merchant->id, $monitor->id));

        $this->assertSame('cancelling', $monitor->refresh()->status);
        $this->assertNull($monitor->cancelled_at);
        $this->assertSame('alert-1', $monitor->subscription_id);
        $this->assertSame('provider_failure', $monitor->last_error_code);
        $this->assertNotNull($monitor->next_attempt_at);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => $r->method() === 'DELETE'));
    }

    public function test_changed_api_credential_requires_reconciliation_instead_of_using_a_different_account(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->setCryptoSettings(['crypto.testnet_key' => 'replacement-key']);
        Http::preventStrayRequests();

        $this->assertFalse(app(CryptoAddressMonitorService::class)->synchronize($this->merchant->id, $monitor->id));

        $this->assertSame('credential_changed', $monitor->refresh()->last_error_code);
        Http::assertNothingSent();
    }

    public function test_renewal_requires_gap_backfill_and_preserves_old_generation_from_stale_cancel_work(): void
    {
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor, 30);
        $this->travel(31)->seconds();
        $this->coverHistory($monitor);
        $this->fakeProvider($monitor, false, true);
        $service = app(CryptoAddressMonitorService::class);
        $this->assertTrue($service->synchronize($this->merchant->id, $monitor->id));
        $this->travel(1)->seconds();
        $monitor->update(['backfill_completed_at' => now()]);
        SystemConfig::set('crypto.subscription_reopen_max_renewals', '1');
        $next = $service->prepare($this->merchant->id, $monitor->crypto_payment_request_id);

        $this->assertTrue($service->synchronize($this->merchant->id, $monitor->id));

        $this->assertSame(2, $next->generation);
        $this->assertNotSame($monitor->callback_uuid, $next->callback_uuid);
        $this->assertSame($next->id, $monitor->paymentRequest->refresh()->current_monitor_id);
        $this->assertSame('cold', $monitor->refresh()->status);
        Http::assertSentCount(2);
    }

    public function test_cross_merchant_monitor_is_not_found_before_remote_actions(): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        $this->expectException(ModelNotFoundException::class);
        try {
            app(CryptoAddressMonitorService::class)->synchronize($this->merchant->id + 1, $monitor->id);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_command_is_inert_when_disabled_and_cancels_expired_alert_when_enabled(): void
    {
        $this->setCryptoSettings(['crypto.subscriptions_enabled' => false]);
        $this->artisan('crypto:maintain-subscriptions')->assertSuccessful();
        $monitor = $this->createCryptoMonitor();
        $this->activateFixture($monitor);
        $this->travel(16)->minutes();
        $this->fakeProvider($monitor, false, true);
        $this->artisan('crypto:maintain-subscriptions --limit=1')->assertSuccessful();
        $this->assertSame('cold', $monitor->refresh()->status);
        $this->assertDatabaseCount('crypto_address_checks', 2);
    }

    private function activateFixture(CryptoAddressMonitor $monitor, int $seconds = 900): void
    {
        $monitor->update(['status' => 'active', 'subscription_id' => 'alert-1', 'activated_at' => now(), 'expires_at' => now()->addSeconds($seconds), 'next_attempt_at' => null]);
    }

    private function coverHistory(CryptoAddressMonitor $monitor): void
    {
        $monitor->update(['backfill_to_block' => 1000, 'backfill_to_hash' => str_repeat('a', 64), 'backfill_completed_at' => now(),
            'cold_scan_to_block' => 1001, 'cold_scan_to_hash' => str_repeat('b', 64), 'cold_scan_checked_at' => now()]);
    }

    private function fakeProvider(CryptoAddressMonitor $monitor, bool $uncertainPost = false, bool $alreadyExists = false, bool $failedDelete = false, array $alertOverrides = [], bool $stopAfterCreate = false): void
    {
        Http::preventStrayRequests();
        $exists = $alreadyExists;
        $alert = array_replace_recursive($this->alertData($monitor), $alertOverrides);
        Http::fake(['https://api.tatum.io/v4/subscription*' => function (Request $r) use (&$exists, $alert, $uncertainPost, $failedDelete, $stopAfterCreate) {
            if (str_ends_with($r->url(), '/chains')) {
                return Http::response($this->alertCapabilities());
            }
            if ($r->method() === 'PUT') {
                return Http::response('', 204);
            }
            if ($r->method() === 'POST') {
                $exists = true;
                if ($stopAfterCreate) {
                    throw new RuntimeException('Worker interrupted after remote creation.');
                }

                return $uncertainPost ? Http::response([], 503) : Http::response(['id' => 'alert-1']);
            }
            if ($r->method() === 'DELETE') {
                if ($failedDelete) {
                    return Http::response([], 503);
                }
                $exists = false;

                return Http::response('', 204);
            }
            if (str_contains($r->url(), '/alert-1')) {
                return $exists ? Http::response($alert) : Http::response([], 404);
            }

            return Http::response($exists ? [$alert] : []);
        }]);
    }
}
