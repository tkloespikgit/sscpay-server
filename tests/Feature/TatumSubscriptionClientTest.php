<?php

namespace Tests\Feature;

use App\Services\TatumSubscriptionClient;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesCryptoMonitor;
use Tests\TestCase;

class TatumSubscriptionClientTest extends TestCase
{
    use CreatesCryptoMonitor;
    use RefreshDatabase;

    #[DataProvider('uncertainCreationResponses')]
    public function test_post_is_not_blindly_retried_after_server_error_or_rate_limit(int $status): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Sleep::fake();
        Http::fake([
            'https://api.tatum.io/v4/subscription/chains' => Http::response($this->alertCapabilities()),
            'https://api.tatum.io/v4/subscription*' => Http::response(['sensitive' => 'do-not-forward'], $status, ['Retry-After' => '1']),
        ]);

        try {
            app(TatumSubscriptionClient::class)->create($monitor);
            $this->fail('Uncertain creation was accepted.');
        } catch (DomainException $exception) {
            $this->assertSame('Tatum subscription creation was not confirmed.', $exception->getMessage());
            $this->assertSame($status, $exception->getCode());
            $this->assertNull($exception->getPrevious());
            Http::assertSentCount(2);
            Sleep::assertNeverSlept();
        }
    }

    public static function uncertainCreationResponses(): array
    {
        return ['server error' => [503], 'rate limit' => [429]];
    }

    #[DataProvider('finalityNetworks')]
    public function test_final_notifications_use_advertised_capabilities_and_cache_the_support_matrix(string $network, string $asset, int $decimals, string $address): void
    {
        $monitor = $this->createCryptoMonitor(['network' => $network, 'asset' => $asset, 'decimals' => $decimals],
            ['network' => $network, 'address' => $address]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.tatum.io/v4/subscription/chains' => Http::response($this->alertCapabilities()),
            'https://api.tatum.io/v4/subscription?type=testnet' => Http::response(['id' => 'alert-1']),
        ]);
        $client = app(TatumSubscriptionClient::class);

        $this->assertSame('alert-1', $client->create($monitor));
        $this->assertSame('alert-1', $client->create($monitor));

        Http::assertSentCount(3);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/chains')));
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r['finality'] === 'final');
    }

    public static function finalityNetworks(): array
    {
        return [
            'ethereum' => ['ethereum-sepolia', 'ETH', 18, '0x'.str_repeat('a', 40)],
            'tron' => ['tron-shasta', 'USDT', 6, 'TJRabPrwbZy45sbavfcjinPJC18kjpRTv8'],
        ];
    }

    #[DataProvider('unsupportedFinality')]
    public function test_finality_is_omitted_without_exact_network_environment_and_type_support(array $chains): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.tatum.io/v4/subscription/chains' => Http::response(['chains' => $chains]),
            'https://api.tatum.io/v4/subscription?type=testnet' => Http::response(['id' => 'alert-1']),
        ]);

        $this->assertSame('alert-1', app(TatumSubscriptionClient::class)->create($monitor));

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && ! isset($r['finality']));
    }

    public static function unsupportedFinality(): array
    {
        $chain = ['chain' => 'ethereum-sepolia', 'testnet' => true, 'types' => ['ADDRESS_EVENT'], 'finality' => true];

        return [
            'unsupported flag' => [[[...$chain, 'finality' => false]]],
            'different network' => [[[...$chain, 'chain' => 'ethereum-mainnet']]],
            'different environment' => [[[...$chain, 'testnet' => false]]],
            'different type' => [[[...$chain, 'types' => ['PAID_FEE']]]],
            'network missing' => [[]],
        ];
    }

    public function test_bitcoin_does_not_request_capabilities_or_send_a_finality_field(): void
    {
        $monitor = $this->createCryptoMonitor(['network' => 'bitcoin-testnet', 'asset' => 'BTC', 'decimals' => 8],
            ['network' => 'bitcoin-testnet', 'address' => 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn']);
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription?type=testnet' => Http::response(['id' => 'alert-1'])]);

        $this->assertSame('alert-1', app(TatumSubscriptionClient::class)->create($monitor));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && ! isset($r['finality']));
    }

    #[DataProvider('invalidCapabilities')]
    public function test_unavailable_capabilities_temporarily_use_standard_notifications_without_repeated_lookups(array $body, int $status): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Sleep::fake();
        Http::fake([
            'https://api.tatum.io/v4/subscription/chains' => Http::response($body, $status),
            'https://api.tatum.io/v4/subscription?type=testnet' => Http::response(['id' => 'alert-1']),
        ]);
        $client = app(TatumSubscriptionClient::class);

        $this->assertSame('alert-1', $client->create($monitor));
        $this->assertSame('alert-1', $client->create($monitor));

        $this->assertCount($status === 503 ? 2 : 1, Http::recorded(fn (Request $r): bool => str_ends_with($r->url(), '/chains')));
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && ! isset($r['finality']));
    }

    public static function invalidCapabilities(): array
    {
        return [
            'provider unavailable' => [[], 503],
            'list missing' => [[], 200],
            'untyped flag' => [['chains' => [['chain' => 'ethereum-sepolia', 'testnet' => true, 'types' => ['ADDRESS_EVENT'], 'finality' => 'true']]], 200],
        ];
    }

    public function test_capability_failure_is_rechecked_after_a_short_cooldown(): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.tatum.io/v4/subscription/chains' => Http::sequence()->push([])->push($this->alertCapabilities()),
            'https://api.tatum.io/v4/subscription?type=testnet' => Http::response(['id' => 'alert-1']),
        ]);
        $client = app(TatumSubscriptionClient::class);
        $this->assertSame('alert-1', $client->create($monitor));
        $this->travel(61)->seconds();

        $this->assertSame('alert-1', $client->create($monitor));

        Http::assertSentCount(4);
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && ($r['finality'] ?? null) === 'final'));
        $this->assertCount(1, Http::recorded(fn (Request $r): bool => $r->method() === 'POST' && ! isset($r['finality'])));
    }

    public function test_idempotent_hmac_setup_waits_for_rate_limit_and_repeats_the_same_configuration(): void
    {
        $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Sleep::fake();
        Http::fake(['https://api.tatum.io/v4/subscription' => Http::sequence()
            ->push([], 429, ['Retry-After' => '1'])->push('', 204)]);

        app(TatumSubscriptionClient::class)->enableHmac('testnet');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request['hmacSecret'] === 'test-testnet-webhook-secret-123456');
        Sleep::assertSequence([Sleep::for(1)->second()]);
    }

    public function test_hmac_setup_is_shared_for_the_same_credential_and_refreshes_after_a_day(): void
    {
        $this->createCryptoMonitor();
        $this->setCryptoSettings(['crypto.api_key' => 'test-testnet-credential',
            'crypto.mainnet_hmac_secret' => 'test-testnet-webhook-secret-123456']);
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription' => Http::response('', 204)]);
        $client = app(TatumSubscriptionClient::class);

        $client->enableHmac('testnet');
        $client->enableHmac('mainnet');
        Http::assertSentCount(1);
        $this->travel(1)->day();
        $client->enableHmac('mainnet');
        Http::assertSentCount(2);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_waiting_hmac_sync_rechecks_the_current_credential_and_secret(bool $rotateCredential): void
    {
        $oldCredential = 'first-testnet-credential';
        $newCredential = $rotateCredential ? 'second-testnet-credential' : $oldCredential;
        $this->setCryptoSettings(['crypto.testnet_key' => $oldCredential, 'crypto.testnet_hmac_secret' => 'first-testnet-hmac-secret']);
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription' => Http::response('', 204)]);
        $client = app(TatumSubscriptionClient::class);
        $lock = Cache::lock('crypto:tatum:subscription-hmac:'.hash('sha256', $oldCredential).':lock', 30);
        $this->assertTrue($lock->get());
        Sleep::fake(syncWithCarbon: true);
        Sleep::whenFakingSleep(function () use ($lock, $client, $newCredential): void {
            $this->setCryptoSettings(['crypto.testnet_key' => $newCredential, 'crypto.testnet_hmac_secret' => 'latest-testnet-hmac-secret']);
            $lock->release();
            $client->enableHmac('testnet');
        });

        try {
            $client->enableHmac('testnet', force: true);
            $this->assertFalse($rotateCredential);
        } catch (DomainException $exception) {
            $this->assertTrue($rotateCredential);
            $this->assertSame('Tatum API credential changed during HMAC synchronization.', $exception->getMessage());
        }

        Http::assertSentCount($rotateCredential ? 1 : 2);
        Http::assertNotSent(fn (Request $request): bool => ! $request->hasHeader('x-api-key', $newCredential)
            || $request['hmacSecret'] !== 'latest-testnet-hmac-secret');
    }

    public function test_failed_hmac_rotation_does_not_reuse_an_old_success_when_the_secret_is_restored(): void
    {
        $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription' => Http::sequence()->push('', 204)->push([], 403)->push('', 204)]);
        $client = app(TatumSubscriptionClient::class);
        $client->enableHmac('testnet');
        $this->setCryptoSettings(['crypto.testnet_hmac_secret' => 'replacement-hmac-secret-12345']);

        try {
            $client->enableHmac('testnet');
            $this->fail('Unconfirmed HMAC synchronization was accepted.');
        } catch (DomainException $exception) {
            $this->assertSame(403, $exception->getCode());
        }
        $this->setCryptoSettings(['crypto.testnet_hmac_secret' => 'test-testnet-webhook-secret-123456']);
        $client->enableHmac('testnet');
        $client->enableHmac('testnet');

        Http::assertSentCount(3);
    }

    public function test_conflicting_secrets_on_a_shared_api_key_cannot_replace_the_active_hmac(): void
    {
        $this->createCryptoMonitor();
        $this->setCryptoSettings(['crypto.api_key' => 'test-testnet-credential']);
        Http::preventStrayRequests();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A shared Tatum API credential requires the same HMAC secret');
        try {
            app(TatumSubscriptionClient::class)->enableHmac('mainnet');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_operator_can_resynchronize_a_cached_hmac_without_processing_a_monitor(): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription' => Http::sequence()->push('', 204)->push([], 403)->push('', 204)]);
        $client = app(TatumSubscriptionClient::class);
        $client->enableHmac('testnet');

        $this->artisan('crypto:maintain-subscriptions --sync-hmac=invalid')->assertExitCode(2);
        $this->artisan('crypto:maintain-subscriptions --sync-hmac')->assertExitCode(2);
        Http::assertSentCount(1);
        $this->artisan('crypto:maintain-subscriptions --sync-hmac=testnet')->assertFailed();
        $this->artisan('crypto:maintain-subscriptions --sync-hmac=testnet')->expectsOutput('HMAC synchronized for testnet.')->assertSuccessful();
        $client->enableHmac('testnet');
        $this->setCryptoSettings(['crypto.subscriptions_enabled' => false]);
        $this->artisan('crypto:maintain-subscriptions --sync-hmac=testnet')->assertFailed();

        Http::assertSentCount(3);
        $this->assertTrue($monitor->refresh()->first_create_pending);
        $this->assertSame('preparing', $monitor->status);
        $this->assertNull($monitor->subscription_id);
    }

    public function test_subscription_lookup_waits_for_provider_rate_limit(): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Sleep::fake();
        Http::fake(['https://api.tatum.io/v4/subscription/alert-1*' => Http::sequence()
            ->push([], 429, ['Retry-After' => '1'])->push($this->alertData($monitor))]);

        $this->assertSame('alert-1', app(TatumSubscriptionClient::class)->get('testnet', 'alert-1')['id']);

        Http::assertSentCount(2);
        Sleep::assertSequence([Sleep::for(1)->second()]);
    }

    #[DataProvider('subscriptionNetworks')]
    public function test_legacy_currency_alias_is_matched_only_with_the_exact_canonical_network(string $network, string $asset, int $decimals, string $address, string $currency): void
    {
        $monitor = $this->createCryptoMonitor(['network' => $network, 'asset' => $asset, 'decimals' => $decimals],
            ['network' => $network, 'address' => $address]);
        $alert = $this->alertData($monitor);
        $alert['chain'] = $network;
        $alert['attr']['chain'] = $currency;
        Http::preventStrayRequests();
        Http::fake([
            'https://api.tatum.io/v4/subscription/alert-1*' => Http::response($alert),
            'https://api.tatum.io/v4/subscription?*' => Http::response([$alert]),
        ]);
        $client = app(TatumSubscriptionClient::class);

        $remote = $client->get($monitor->environment, 'alert-1');

        $this->assertTrue($client->matches($monitor, $remote));
        $this->assertSame(['alert-1'], $client->matchingIds($monitor));
        Http::assertSentCount(2);
    }

    public static function subscriptionNetworks(): array
    {
        return [
            'BTC mainnet' => ['bitcoin-mainnet', 'BTC', 8, '1BoatSLRHtKNngkdXEeobR76b53LETtpyT', 'BTC'],
            'BTC testnet' => ['bitcoin-testnet', 'BTC', 8, 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn', 'BTC'],
            'LTC mainnet' => ['litecoin-mainnet', 'LTC', 8, 'LZMFvW5GSFwwz6bAsAT37h6ej8H8QwMSHk', 'LTC'],
            'LTC testnet' => ['litecoin-testnet', 'LTC', 8, 'mzBc4XEFSdzCDcTxAgf6EZXgsZWpztRhef', 'LTC'],
            'ETH mainnet' => ['ethereum-mainnet', 'ETH', 18, '0x'.str_repeat('a', 40), 'ETH'],
            'ETH Sepolia' => ['ethereum-sepolia', 'ETH', 18, '0x'.str_repeat('a', 40), 'ETH'],
            'TRON mainnet' => ['tron-mainnet', 'USDT', 6, 'TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL', 'TRON'],
            'TRON Shasta' => ['tron-shasta', 'USDT', 6, 'TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL', 'TRON'],
        ];
    }

    #[DataProvider('invalidLegacyAlerts')]
    public function test_legacy_alias_never_relaxes_network_binding_address_callback_or_health_checks(array $changes): void
    {
        $monitor = $this->createCryptoMonitor(['network' => 'bitcoin-testnet', 'asset' => 'BTC', 'decimals' => 8],
            ['network' => 'bitcoin-testnet', 'address' => 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn']);
        $alert = $this->alertData($monitor);
        $alert['chain'] = 'bitcoin-testnet';
        $alert['attr']['chain'] = 'BTC';
        $alert = array_replace_recursive($alert, $changes);
        Http::preventStrayRequests();

        $this->assertFalse(app(TatumSubscriptionClient::class)->matches($monitor, $alert));

        Http::assertNothingSent();
    }

    public static function invalidLegacyAlerts(): array
    {
        return [
            'mainnet mismatch' => [['chain' => 'bitcoin-mainnet']],
            'ambiguous network' => [['chain' => null]],
            'other family' => [['attr' => ['chain' => 'LTC']]],
            'unknown alias' => [['attr' => ['chain' => 'btc']]],
            'conflicting attribute network' => [['attr' => ['chain' => 'bitcoin-mainnet']]],
            'conflicting top-level network' => [['chain' => 'bitcoin-mainnet', 'attr' => ['chain' => 'bitcoin-testnet']]],
            'wrong address' => [['attr' => ['address' => 'different-address']]],
            'wrong callback' => [['attr' => ['url' => 'https://other.example.test/callback']]],
            'wrong event type' => [['type' => 'INCOMING_NATIVE_TX']],
            'paused' => [['paused' => true]],
            'inactive' => [['status' => 'paused']],
            'unsupported template' => [['templateId' => 'custom-template']],
        ];
    }

    public function test_bare_legacy_currency_without_canonical_network_is_not_accepted(): void
    {
        $monitor = $this->createCryptoMonitor(['network' => 'bitcoin-testnet', 'asset' => 'BTC', 'decimals' => 8],
            ['network' => 'bitcoin-testnet', 'address' => 'mipcBbFg9gMiCh81Kj8tqqdgoZub1ZJRfn']);
        $alert = $this->alertData($monitor);
        $alert['attr']['chain'] = 'BTC';
        Http::preventStrayRequests();

        $this->assertFalse(app(TatumSubscriptionClient::class)->identifies($monitor, $alert));

        Http::assertNothingSent();
    }

    public function test_matching_alert_on_second_page_is_found_using_exact_url_chain_and_address(): void
    {
        $monitor = $this->createCryptoMonitor();
        $target = $this->alertData($monitor);
        $other = $target;
        $other['attr']['url'] = 'https://other.example.test/callback';
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription*' => fn (Request $r) => Http::response((int) $r['offset'] === 0 ? array_fill(0, 50, $other) : [$target])]);

        $ids = app(TatumSubscriptionClient::class)->matchingIds($monitor);

        $this->assertSame(['alert-1'], $ids);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r): bool => $r['chain'] === 'ethereum-sepolia' && $r['address'] === $monitor->address->address && (int) $r['offset'] === 50);
    }

    public function test_page_limit_is_a_failure_instead_of_proof_that_subscription_does_not_exist(): void
    {
        $monitor = $this->createCryptoMonitor();
        $other = $this->alertData($monitor);
        $other['attr']['url'] = 'https://other.example.test/callback';
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription*' => Http::response(array_fill(0, 50, $other))]);
        $this->expectException(DomainException::class);
        try {
            app(TatumSubscriptionClient::class)->matchingIds($monitor);
        } finally {
            Http::assertSentCount(3);
            Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
        }
    }

    public function test_paused_matching_alert_is_found_but_cannot_be_claimed_healthy(): void
    {
        $monitor = $this->createCryptoMonitor();
        $paused = [...$this->alertData($monitor), 'paused' => true];
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription*' => Http::response([$paused])]);
        $client = app(TatumSubscriptionClient::class);

        $this->assertSame(['alert-1'], $client->matchingIds($monitor));
        $this->assertFalse($client->matches($monitor, $paused));
        $this->assertTrue($client->identifies($monitor, $paused));
    }

    public function test_absent_remote_alert_can_be_cancelled_idempotently(): void
    {
        $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription/absent*' => Http::response([], 404)]);
        $client = app(TatumSubscriptionClient::class);

        $this->assertNull($client->get('testnet', 'absent'));
        $client->cancel('testnet', 'absent');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && $r['type'] === 'testnet');
    }

    #[DataProvider('absentSubscriptions')]
    public function test_missing_subscription_on_either_network_is_absent_when_tatum_returns_403(string $environment, int $status, array $body): void
    {
        $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription/absent*' => Http::response($body, $status)]);
        $client = app(TatumSubscriptionClient::class);

        $this->assertNull($client->get($environment, 'absent'));
        $client->cancel($environment, 'absent');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request['type'] === $environment);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request['type'] === $environment);
    }

    public static function absentSubscriptions(): array
    {
        return [
            'mainnet does not exist' => ['mainnet', 403, ['statusCode' => 403, 'errorCode' => 'subscription.not.exists', 'message' => 'No such subscription.']],
            'testnet does not exist' => ['testnet', 403, ['statusCode' => 403, 'errorCode' => 'subscription.not.exists', 'message' => 'No such subscription.']],
            'testnet namespace mismatch' => ['testnet', 403, ['statusCode' => 403, 'errorCode' => 'subscription.subscription.not.match', 'message' => 'No such subscription absent for testnet.']],
        ];
    }

    public function test_other_forbidden_subscription_responses_are_not_treated_as_missing(): void
    {
        $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake(['https://api.tatum.io/v4/subscription/absent*' => Http::response([
            'statusCode' => 403, 'errorCode' => 'subscription.plan.exceeded', 'message' => 'Maximum overall subscriptions count for free plan is 5.',
        ], 403)]);
        $client = app(TatumSubscriptionClient::class);

        try {
            $client->get('mainnet', 'absent');
            $this->fail('A plan limit is not a missing subscription.');
        } catch (DomainException $exception) {
            $this->assertSame('Tatum subscription lookup failed.', $exception->getMessage());
        }
    }

    public function test_unsafe_identifier_never_reaches_any_provider_endpoint(): void
    {
        Http::preventStrayRequests();
        $this->expectException(DomainException::class);
        try {
            app(TatumSubscriptionClient::class)->cancel('mainnet', '../wallet/priv');
        } finally {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('notificationChainNames')]
    public function test_create_and_reconciliation_use_the_chain_name_tatum_accepts(
        string $network,
        string $asset,
        int $decimals,
        string $address,
        string $remote,
    ): void {
        $monitor = $this->createCryptoMonitor(['network' => $network, 'asset' => $asset, 'decimals' => $decimals],
            ['network' => $network, 'address' => $address]);
        $alert = $this->alertData($monitor);
        $alert['attr']['chain'] = $remote;
        Http::preventStrayRequests();
        Http::fake([
            'https://api.tatum.io/v4/subscription/chains' => Http::response($this->alertCapabilities()),
            'https://api.tatum.io/v4/subscription*' => fn (Request $request) => $request->method() === 'POST'
                ? Http::response(['id' => 'alert-1']) : Http::response([$alert]),
        ]);
        $client = app(TatumSubscriptionClient::class);

        $this->assertSame('alert-1', $client->create($monitor));
        $this->assertSame(['alert-1'], $client->matchingIds($monitor));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && ($request['attr']['chain'] ?? null) === $remote
            && ($network === 'tron-shasta' ? $request['finality'] === 'final' : ! isset($request['finality'])));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && ($request['chain'] ?? null) === $remote);
        if ($network !== 'tron-shasta') {
            Http::assertNotSent(fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/chains'));
        }
    }

    public static function notificationChainNames(): array
    {
        return [
            'LTC mainnet' => ['litecoin-mainnet', 'LTC', 8, 'LZMFvW5GSFwwz6bAsAT37h6ej8H8QwMSHk', 'litecoin-core-mainnet'],
            'LTC testnet' => ['litecoin-testnet', 'LTC', 8, 'mzBc4XEFSdzCDcTxAgf6EZXgsZWpztRhef', 'litecoin-core-testnet'],
            'TRON Shasta' => ['tron-shasta', 'USDT', 6, 'TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL', 'tron-testnet'],
        ];
    }

    #[DataProvider('litecoinCurrencyAliases')]
    public function test_litecoin_currency_alias_requires_the_matching_provider_network(?string $chain, string $attribute, bool $accepted): void
    {
        $monitor = $this->createCryptoMonitor(['network' => 'litecoin-testnet', 'asset' => 'LTC', 'decimals' => 8],
            ['network' => 'litecoin-testnet', 'address' => 'mzBc4XEFSdzCDcTxAgf6EZXgsZWpztRhef']);
        $alert = $this->alertData($monitor);
        if ($chain !== null) {
            $alert['chain'] = $chain;
        }
        $alert['attr']['chain'] = $attribute;
        Http::preventStrayRequests();

        $this->assertSame($accepted, app(TatumSubscriptionClient::class)->identifies($monitor, $alert));

        Http::assertNothingSent();
    }

    public static function litecoinCurrencyAliases(): array
    {
        return [
            'provider chain' => ['litecoin-core-testnet', 'LTC', true],
            'mainnet provider chain' => ['litecoin-core-mainnet', 'LTC', false],
            'currency without a chain' => [null, 'LTC', false],
        ];
    }

    public function test_redirect_cannot_send_credentials_to_another_host(): void
    {
        $monitor = $this->createCryptoMonitor();
        Http::preventStrayRequests();
        Http::fake([
            'https://api.tatum.io/v4/subscription/chains' => Http::response($this->alertCapabilities()),
            'https://api.tatum.io/v4/subscription*' => Http::response('', 302, ['Location' => 'https://other.example.test/']),
        ]);
        $this->expectException(DomainException::class);
        try {
            app(TatumSubscriptionClient::class)->create($monitor);
        } finally {
            Http::assertSentCount(2);
        }
    }
}
