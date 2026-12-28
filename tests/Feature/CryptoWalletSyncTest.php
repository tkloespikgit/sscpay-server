<?php

namespace Tests\Feature;

use App\Models\CryptoAddress;
use App\Models\CryptoAddressCheck;
use App\Models\CryptoAssetBalance;
use App\Models\CryptoChainEvent;
use App\Models\CryptoLedgerEntry;
use App\Models\CryptoPaymentRequest;
use App\Models\CryptoPaymentResolution;
use App\Models\CryptoWebhookReceipt;
use App\Models\Merchant;
use App\Models\PaymentMethod;
use App\Models\SystemConfig;
use App\Models\User;
use App\Services\CryptoAddressAllocationService;
use App\Services\CryptoAddressDerivationService;
use App\Services\CryptoPaymentEvidenceService;
use App\Services\CryptoPaymentRequestService;
use App\Services\CryptoSettlementService;
use App\Services\CryptoWalletAccessService;
use App\Services\CryptoWalletImportService;
use App\Support\CryptoAssetRegistry;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoPublicKey;
use App\Support\Permissions;
use App\Support\WalletReleaseManifest;
use Carbon\CarbonImmutable;
use Database\Seeders\CryptoPaymentTemplatesSeeder;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\Concerns\ApprovesWalletRollout;
use Tests\Concerns\CreatesTestOrders;
use Tests\TestCase;

class CryptoWalletSyncTest extends TestCase
{
    use ApprovesWalletRollout;
    use CreatesTestOrders;
    use LazilyRefreshDatabase;

    private const ORIGIN = 'https://wallet.example.test';

    private const BTC_GENESIS = '000000000019d6689c085ae165831e934ff763ae46a2a6c172b3f1b60a8ce26f';

    private const TESTNET_3 = '000000000933ea01ad0ee984209779baaec3ced90fa3f408719526f8d77f4943';

    private const TESTNET_4 = '00000000da84f2bafbbc53dee25a72ae507ff4914b867c565be350b0da8bf043';

    private const SEPOLIA_CONTRACT = '0xcccccccccccccccccccccccccccccccccccccccc';

    private const SHASTA_CONTRACT = 'TWCL826n2tBuoR7mp6oj5FzgitmfWSwCGZ';

    private const SHASTA_GENESIS = '0000000000000000de1aa88295e1fcf982742f773e0419c5a9c134c994a9059e';

    private User $owner;

    private PaymentMethod $method;

    private CryptoWalletAccessService $access;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        if (in_array('wallet-interop', $this->groups(), true)) {
            if (getenv('SSCPAY_WALLET_INTEROP') !== '1') {
                $this->markTestSkipped('Build wallet/ and set SSCPAY_WALLET_INTEROP=1 to run the compiled client.');
            }
            $this->assertFalse(app()->configurationIsCached());
            $this->assertSame('sqlite', config('database.default'));
            $this->assertEmpty(config('database.connections.sqlite.url'));
            $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        }
        Http::preventStrayRequests();
        config(['app.url' => self::ORIGIN]);
        $this->createMerchantAndApplication();
        $this->seed(CryptoPaymentTemplatesSeeder::class);
        $clock = \Mockery::mock(Google2FA::class)->makePartial();
        $clock->shouldReceive('getTimestamp')->andReturnUsing(fn (): int => intdiv(now()->timestamp, 30));
        $this->app->instance(Google2FA::class, $clock);
        $this->owner = User::factory()->create(['is_super_admin' => true, 'status' => true, 'merchant_id' => null]);
        $this->owner->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        SystemConfig::set('crypto.quote_markup_percent', '2');
        SystemConfig::set('crypto.quote_ttl_seconds', '900');
        SystemConfig::set('crypto.max_market_price_age_seconds', '60');
        $this->key = sodium_crypto_sign_keypair();
        $this->access = app(CryptoWalletAccessService::class);
    }

    public function test_mainnet_checkout_rechecks_active_custodian_and_assignment_even_if_old_pivot_survives(): void
    {
        $this->useMainnetMethod();
        $id = $this->merchant->id;
        $this->mockPlatformWalletRelease();
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($this->method, $id));
        $this->owner->update(['status' => false]);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($this->method, $id));
        $this->owner->update(['status' => true]);
        $other = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false]);
        DB::table('merchants')->where('id', $id)->update(['owner_id' => $other->id]);
        $this->assertTrue(PaymentMethod::query()->forMerchant($id)->whereKey($this->method->id)->exists());
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($this->method, $id));
        DB::table('merchants')->where('id', $id)->update(['owner_id' => null]);
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($this->method, $id));
        $this->method->assignedMerchants()->detach($id);
        $this->assertFalse(CryptoNetworkPolicy::allowsCheckout($this->method, $id));
    }

    public function test_shared_wallet_snapshot_excludes_other_merchants_and_picks_up_old_address_changes_after_resume(): void
    {
        $this->useMainnetMethod();
        $first = $this->prepare($this->merchant);
        $other = Merchant::create(['name' => 'Other merchant', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $foreign = $this->prepare($other);
        $second = $this->prepare($this->merchant);
        $session = $this->pair($this->merchant);
        $token = $session['token'];
        $binding = $session['binding'];
        $this->assertSame('user:'.$this->owner->id, $binding['owner']);
        $this->assertSame((string) $this->merchant->id, $binding['merchant_id']);
        $this->getSigned('/wallet/v1/bindings', $token)->assertExactJson(['bindings' => [$binding]]);
        $path = '/wallet/v1/addresses?binding='.$binding['ref'].'&limit=1';
        $page = $this->getSigned($path, $token)->assertOk()->assertJsonPath('snapshot', true)->assertJsonPath('has_more', true)
            ->assertJsonCount(1, 'items')->assertJsonPath('items.0.index', 2)->assertJsonPath('items.0.address', $first->cryptoAddress->address)
            ->assertDontSee('xpub')->assertDontSee('customer')->assertDontSee('quote_snapshot')->json();
        $second->update(['status' => 'expired']);
        $first->update(['status' => 'review', 'review_reason' => 'additional_payment']);
        $next = $this->getSigned($path.'&cursor='.$page['cursor'], $token)->assertOk()->assertJsonPath('snapshot', false)
            ->assertJsonPath('has_more', false)->assertJsonPath('items.0.index', 4)->assertJsonPath('items.0.status', 'preparing')->json();
        $this->getSigned($path.'&cursor='.$page['cursor'], $token)->assertExactJson($next);
        $delta = $this->getSigned(str_replace('limit=1', 'limit=100', $path).'&cursor='.$next['cursor'], $token)
            ->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('items.0.review', true)
            ->assertJsonPath('items.1.status', 'expired')->assertDontSee($foreign->cryptoAddress->address)->json();
        $this->assertGreaterThan($page['items'][0]['version'], $delta['items'][0]['version']);
        $this->getSigned($path.'&cursor='.$delta['cursor'], $token)->assertJsonCount(0, 'items');
        $this->getSigned('/wallet/v1/addresses/'.$page['items'][0]['ref'], $token)->assertJsonPath('item.review', true);
        $this->getSigned($path.'&cursor='.str_repeat('a', 64), $token)->assertStatus(409);
        $foreignSession = $this->pair($other);
        $this->getSigned($path, $foreignSession['token'])->assertNotFound();
        $this->getSigned('/wallet/v1/addresses/'.$page['items'][0]['ref'], $foreignSession['token'])->assertNotFound();
        $this->getSigned('/wallet/v1/addresses?binding='.$foreignSession['binding']['ref'].'&cursor='.$delta['cursor'],
            $foreignSession['token'])->assertStatus(409);
        $export = json_decode($this->access->export($this->owner, $this->method, $other->id, $this->code()), true);
        $this->assertSame([$foreign->cryptoAddress->address], array_column($export['items'], 'address'));
        $this->assertSame($foreignSession['binding'], $export['binding']);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        Http::assertNothingSent();
    }

    public function test_wallet_pairing_export_and_signed_requests_use_only_the_configured_wallet_site(): void
    {
        config(['app.url' => 'https://pay.example.test', 'app.wallet_base_url' => self::ORIGIN.'/']);
        $this->useMainnetMethod();
        $issued = $this->issue($this->merchant);
        $this->assertSame(self::ORIGIN, $issued['origin']);
        $export = $this->access->export($this->owner, $this->method, $this->merchant->id, $this->code());
        $this->assertSame(self::ORIGIN, json_decode($export, true, flags: JSON_THROW_ON_ERROR)['origin']);

        $token = $this->exchange($issued['code'])->assertOk()->json('token');
        $this->getSigned('/wallet/v1/bindings', $token, origin: 'https://pay.example.test')->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $token)->assertOk();
        $this->assertSame('https://pay.example.test', config('app.url'));
    }

    public function test_an_existing_device_cannot_move_to_another_wallet_site_with_its_old_token(): void
    {
        $this->useMainnetMethod();
        $token = $this->pair($this->merchant)['token'];
        config(['app.wallet_base_url' => 'https://api.example.test']);

        $this->getSigned('/wallet/v1/bindings', $token)->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $token, origin: 'https://api.example.test')->assertForbidden();
        $this->assertNotNull(DB::table('crypto_wallet_devices')->sole()->revoked_at);
    }

    #[TestWith(['http://api.example.test'])]
    #[TestWith(['https://api.example.test/api'])]
    #[TestWith(['https://api.example.test?site=1'])]
    public function test_invalid_wallet_site_prevents_pairing_instead_of_falling_back_to_the_payment_site(string $url): void
    {
        config(['app.wallet_base_url' => $url]);
        $this->useMainnetMethod();
        try {
            $this->issue($this->merchant);
            $this->fail('Pairing requires a valid HTTPS origin.');
        } catch (ValidationException $exception) {
            $this->assertSame(['merchant_id' => [__('wallet_access.origin')]], $exception->errors());
        }
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
    }

    public function test_batch_readers_use_one_totp_for_five_assets_and_can_be_revoked_independently(): void
    {
        $methods = [];
        foreach (['bitcoin-mainnet:BTC', 'litecoin-mainnet:LTC', 'ethereum-mainnet:ETH', 'ethereum-mainnet:USDT', 'tron-mainnet:USDT'] as $asset) {
            $this->useMainnetMethod(...explode(':', $asset));
            $methods[] = $this->method->id;
        }
        $merchantId = $this->merchant->id;
        $this->assertSame([], $this->access->pairingCandidates($this->owner, $this->method, false));
        $candidates = $this->access->pairingCandidates($this->owner, $this->method, false, $merchantId);
        $this->assertSame(array_slice($methods, 0, 4), array_keys($candidates));
        $additional = array_map('strval', array_keys($candidates));
        $code = $this->code();

        $json = $this->access->pair($this->owner, $this->method, $merchantId, $code, $additional);
        $package = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['origin', 'mode', 'pairings'], array_keys($package));
        $this->assertSame(self::ORIGIN, $package['origin']);
        $this->assertSame('readonly', $package['mode']);
        $this->assertSame([(string) $this->method->id, ...$additional], array_column(array_column($package['pairings'], 'binding'), 'method_id'));
        $this->assertSame(5, count(array_unique(array_column($package['pairings'], 'code'))));
        try {
            $this->access->pair($this->owner, $this->method, $merchantId, $code, $additional);
            $this->fail('A batch cannot reuse an accepted authenticator code.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mfa_code', $exception->errors());
        }
        $this->assertDatabaseCount('crypto_wallet_devices', 5);
        $this->assertDatabaseCount('crypto_wallet_access_logs', 5);
        $tokens = [];
        foreach ($package['pairings'] as $entry) {
            $this->assertSame(['code', 'binding'], array_keys($entry));
            $this->assertSame((string) $merchantId, $entry['binding']['merchant_id']);
            $response = $this->exchange($entry['code'], ['binding' => $entry['binding']['ref'], 'mode' => $package['mode']])
                ->assertOk()->assertJsonPath('binding', $entry['binding']);
            $this->assertNotNull($response->json('expires_at'));
            $tokens[] = $response->json('token');
        }
        $this->assertSame(1, $this->access->revoke($this->owner, $this->method, $this->code(), $merchantId));
        $this->getSigned('/wallet/v1/bindings', $tokens[0])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $tokens[1])->assertOk();
    }

    #[TestWith([false, false])]
    #[TestWith([true, true])]
    public function test_batch_channel_pairing_preserves_the_custodian_and_mode_on_every_device(bool $merchantOwned, bool $automatic): void
    {
        if ($merchantOwned) {
            $this->useMerchantOwner();
        }
        $this->useMainnetMethod('ethereum-mainnet', 'USDT');
        $erc20 = $this->method;
        $this->useMainnetMethod('tron-mainnet', 'USDT');
        $this->assertSame([$erc20->id], array_keys($this->access->pairingCandidates($this->owner, $this->method, true)));

        $json = $this->access->pairChannel($this->owner, $this->method, $this->code(), true, $automatic,
            deviceName: 'Finance', additionalMethodIds: [$erc20->id]);
        $package = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($automatic ? 'automatic' : 'manual', $package['mode']);
        $this->assertCount(2, $package['pairings']);
        foreach ($package['pairings'] as $entry) {
            $this->assertDatabaseHas('crypto_wallet_devices', ['payment_method_id' => $entry['binding']['method_id'],
                'device_name' => 'Finance', 'sweep_mode' => $package['mode']]);
            $this->exchange($entry['code'], ['binding' => $entry['binding']['ref'], 'mode' => $package['mode']])
                ->assertOk()->assertJsonPath('expires_at', null)
                ->assertJsonPath('binding.merchant_id', $merchantOwned ? (string) $this->merchant->id : 'channel')
                ->assertJsonPath('binding.owner', $merchantOwned ? 'merchant:'.$this->merchant->id : 'user:'.$this->owner->id);
        }
    }

    public function test_batch_exchange_requires_the_signed_binding_and_mode_before_consuming_the_code_or_replacing_a_device(): void
    {
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $bitcoin = $this->method;
        $this->useMainnetMethod();
        $active = $this->pairChannel(allowAutomatic: false);
        $payload = $this->access->pairChannel($this->owner, $this->method, $this->code(), true, additionalMethodIds: [$bitcoin->id]);
        [$first, $second] = json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['pairings'];
        $code = $first['code'];
        $expected = ['binding' => $first['binding']['ref'], 'mode' => 'manual'];

        $this->exchange($code)->assertUnauthorized();
        $this->exchange($code, ['binding' => $expected['binding']])->assertBadRequest();
        $this->exchange($code, ['binding' => null, 'mode' => 'manual'])->assertBadRequest();
        $this->exchange($code, ['mode' => 'manual', 'binding' => $expected['binding']])->assertBadRequest();
        $this->exchange($code, ['binding' => $expected['binding'], 'mode' => 'unknown'])->assertBadRequest();
        $this->exchange($code, ['binding' => $second['binding']['ref']] + $expected)->assertForbidden();
        $this->exchange($code, ['binding' => $expected['binding'], 'mode' => 'automatic'])->assertForbidden();
        $this->getSigned('/wallet/v1/bindings', $active['token'])->assertOk();
        $this->exchange($code, $expected)->assertOk()->assertJsonPath('binding', $first['binding']);
        $this->getSigned('/wallet/v1/bindings', $active['token'])->assertUnauthorized();
        $this->exchange($code, $expected)->assertUnauthorized();
    }

    public function test_batch_readers_recheck_the_merchant_assignment_before_invalidating_existing_codes(): void
    {
        $this->useMainnetMethod();
        $base = $this->method;
        $pending = $this->issue($this->merchant);
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->method->assignedMerchants()->detach($this->merchant);
        $this->assertSame([], $this->access->pairingCandidates($this->owner, $base, false, $this->merchant->id));

        try {
            $this->access->pair($this->owner, $base, $this->merchant->id, $this->code(), [$this->method->id]);
            $this->fail('A detached merchant without history cannot join the batch.');
        } catch (ValidationException $exception) {
            $this->assertSame(['merchant_id' => [__('wallet_access.invalid')]], $exception->errors());
        }
        $this->assertDatabaseCount('crypto_wallet_devices', 1);
        $this->exchange($pending['code'])->assertOk();
    }

    public function test_batch_pairing_rejects_mixed_environments_duplicate_or_invalid_ids_and_excess_channels(): void
    {
        $this->useSepoliaMethod('ETH');
        $other = $this->method->id;
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->assertSame([], $this->access->pairingCandidates($this->owner, $this->method, false, $this->merchant->id));

        foreach ([[$other], [$this->method->id], [$other, (string) $other], [true], ['1x'], [1, 2, 3, 4, 5]] as $ids) {
            try {
                $this->access->pair($this->owner, $this->method, $this->merchant->id, $this->code(), $ids);
                $this->fail('An invalid batch must fail as a whole.');
            } catch (ValidationException $exception) {
                $this->assertSame(['additional_method_ids' => [__('wallet_access.batch_invalid')]], $exception->errors());
            }
        }
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
    }

    #[TestWith(['ETH'])]
    #[TestWith(['USDT'])]
    public function test_batch_pairing_excludes_another_channel_for_the_same_asset_or_receiving_branch(string $asset): void
    {
        $this->useSepoliaMethod('ETH');
        $base = $this->method;
        $this->useSepoliaMethod($asset, swapBranches: true);
        $this->assertSame([], $this->access->pairingCandidates($this->owner, $base, false, $this->merchant->id));

        try {
            $this->access->pair($this->owner, $base, $this->merchant->id, $this->code(), [$this->method->id]);
            $this->fail('Each asset and receiving branch must be unique in a batch.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('additional_method_ids', $exception->errors());
        }
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
    }

    public function test_batch_readers_cannot_include_a_shared_channel_assigned_to_the_merchant_but_owned_by_the_platform(): void
    {
        $this->useUtxoMethod('bitcoin-testnet', self::TESTNET_3);
        $shared = $this->method;
        $this->useMerchantOwner();
        $this->useSepoliaMethod('ETH');
        $this->assertSame([], $this->access->pairingCandidates($this->owner, $this->method, false, $this->merchant->id));

        try {
            $this->access->pair($this->owner, $this->method, $this->merchant->id, $this->code(), [$shared->id]);
            $this->fail('An assignment does not grant pairing rights over a platform wallet.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('crypto_wallet_devices', 0);
        }
    }

    public function test_batch_channel_pairing_rechecks_each_network_permission_before_downgrading_an_existing_device(): void
    {
        $this->useMerchantOwner();
        $this->useMainnetMethod();
        $base = $this->method;
        $device = $this->pairChannel();
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->owner->revokePermissionTo(Permissions::CRYPTO_WALLET_SWEEP_CHECK);
        $this->assertSame([], $this->access->pairingCandidates($this->owner, $base, true));

        try {
            $this->access->pairChannel($this->owner, $base, $this->code(), true, additionalMethodIds: [$this->method->id]);
            $this->fail('A permission for Ethereum does not cover Bitcoin.');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('crypto_wallet_devices', 1);
            $this->getSigned('/wallet/v1/bindings', $device['token'])->assertOk();
        }
    }

    public function test_batch_channel_pairing_cannot_resume_a_paused_channel_or_replace_devices(): void
    {
        $this->useMainnetMethod();
        $base = $this->method;
        $this->useMainnetMethod('tron-mainnet', 'USDT');
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        $this->assertSame([], $this->access->pairingCandidates($this->owner, $base, true));

        foreach ([false, true] as $replace) {
            try {
                $this->access->pairChannel($this->owner, $base, $this->code(), true, replaceDevice: $replace, additionalMethodIds: [$this->method->id]);
                $this->fail('Paused channels and device replacement require separate confirmation.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('additional_method_ids', $exception->errors());
            }
        }
        $this->assertNotNull(DB::table('crypto_wallet_bindings')->where('payment_method_id', $this->method->id)->value('sweep_paused_at'));
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
    }

    public function test_a_code_is_single_use_and_tokens_are_bound_to_origin_device_time_query_and_nonce(): void
    {
        $this->useMainnetMethod();
        $issued = $this->issue($this->merchant);
        $session = $this->exchange($issued['code'])->assertOk()->json();
        $this->exchange($issued['code'])->assertUnauthorized();
        $token = $session['token'];
        $this->assertDatabaseHas('crypto_wallet_devices', ['code_hash' => null, 'token_hash' => hash('sha256', $token)]);
        $nonce = bin2hex(random_bytes(16));
        $path = '/wallet/v1/bindings';
        $this->getSigned($path, $token, $nonce)->assertOk();
        $this->getSigned($path, $token, $nonce)->assertUnauthorized();
        $this->getSigned($path, $token, time: now()->timestamp - 121)->assertUnauthorized();
        $this->getSigned($path, $token, signAs: $path.'?merchant_id=1')->assertUnauthorized();
        $this->getSigned($path.'?merchant_id=1', $token)->assertStatus(400);
        $this->getSigned($path, $token, origin: 'https://other.example.test')->assertUnauthorized();
        $this->getSigned($path, $token, origin: 'http://wallet.example.test')->assertStatus(400);
        $this->key = sodium_crypto_sign_keypair();
        $this->getSigned($path, $token)->assertUnauthorized();
        $this->getSigned($path, bin2hex(random_bytes(32)))->assertUnauthorized();
        $logs = json_encode(DB::table('crypto_wallet_access_logs')->get(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($token, $logs);
        $this->assertStringNotContainsString($issued['code'], $logs);
    }

    private function publishDeviceUpdateFixtures(Filesystem $disk): string
    {
        $pair = sodium_crypto_sign_keypair();
        $publicKey = base64_encode(sodium_crypto_sign_publickey($pair));
        config([
            'wallet-release.channel' => 'main', 'wallet-release.branch' => 'main',
            'wallet-release.directory' => $disk->path('releases'),
            'wallet-release.public_key' => $publicKey,
        ]);
        foreach (['1.0.1', '1.0.2'] as $version) {
            $directory = 'releases/'.$version.'/';
            $disk->put($directory.'platforms.json', json_encode(array_keys(WalletReleaseManifest::PLATFORMS), JSON_THROW_ON_ERROR));
            foreach (WalletReleaseManifest::PLATFORMS as $platform => $extension) {
                $file = "SSCPay-Wallet-{$version}-{$platform}.{$extension}";
                $bytes = "binary\x00{$platform}";
                $json = str_replace("\n    ", "\n  ", json_encode([
                    'format' => 'sscpay-wallet-release-v1', 'version' => $version, 'platform' => $platform,
                    'file' => $file, 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
                ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))."\n";
                $disk->put($directory.$file, $bytes);
                $disk->put($directory.$file.'.json', $json);
                $disk->put($directory.$file.'.sig', sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair)));
            }
        }

        return $publicKey;
    }

    public function test_wallet_updates_use_the_signed_current_release_without_a_panel_session_or_sweep_authority(): void
    {
        config(['app.url' => 'https://pay.example.test', 'app.wallet_base_url' => self::ORIGIN]);
        $this->useMainnetMethod();
        $token = $this->pairChannel(allowAutomatic: false)['token'];
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        $disk = Storage::fake('wallet-device-update');
        $path = '/wallet/v1/updates/linux-x64';
        config(['wallet-release.public_key' => null]);
        $this->getSigned($path, $token, origin: 'https://pay.example.test')->assertUnauthorized();
        $this->getSigned($path, $token)->assertNoContent();
        $this->publishDeviceUpdateFixtures($disk);
        foreach (WalletReleaseManifest::PLATFORMS as $platform => $extension) {
            $uri = '/wallet/v1/updates/'.$platform;
            $file = "SSCPay-Wallet-1.0.2-{$platform}.{$extension}";
            $archive = 'releases/1.0.2/'.$file;
            $response = $this->getSigned($uri, $token)->assertOk()->assertExactJson([
                'manifest' => base64_encode($disk->get($archive.'.json')),
                'signature' => base64_encode($disk->get($archive.'.sig')),
            ]);
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $download = $this->getSigned($uri.'/1.0.2/archive', $token)->assertOk()->assertDownload($file)
                ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Content-Length', (string) $disk->size($archive));
            $this->assertTrue($download->headers->hasCacheControlDirective('no-store'));
            $this->assertTrue($download->headers->hasCacheControlDirective('no-transform'));
            $this->assertSame($disk->path($archive), $download->getFile()->getPathname());
        }
        $this->getSigned($path.'/1.0.1/archive', $token)->assertNotFound();
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'update-check', 'merchant_id' => null]);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'update-archive', 'payment_method_id' => $this->method->id]);
        $this->assertDatabaseMissing('crypto_wallet_access_logs', ['operation' => 'auto-sweep-check']);

        $archive = 'releases/1.0.2/SSCPay-Wallet-1.0.2-linux-x64.tar.gz';
        $disk->put($archive, str_repeat('x', $disk->size($archive)));
        $this->getSigned($path.'/1.0.2/archive', $token)->assertNotFound();
        $disk->put($archive.'.sig', str_repeat('x', SODIUM_CRYPTO_SIGN_BYTES));
        $this->getSigned($path, $token)->assertNoContent();
        Http::assertNothingSent();
    }

    public function test_wallet_updates_reject_replayed_or_changed_signed_paths_and_revoked_devices_with_401(): void
    {
        $this->useMainnetMethod();
        $token = $this->pairChannel()['token'];
        $path = '/wallet/v1/updates/darwin-arm64';
        $archive = $path.'/1.0.2/archive';
        $nonce = bin2hex(random_bytes(16));
        config(['wallet-release.public_key' => null]);

        $this->getSigned($path, '')->assertUnauthorized();
        $this->getSigned($archive, '')->assertUnauthorized();
        $this->getSigned($path, $token, signAs: '/wallet/v1/bindings')->assertUnauthorized();
        $this->getSigned($path, $token, $nonce)->assertNoContent();
        $this->getSigned($archive, $token, $nonce)->assertUnauthorized();
        $this->getSigned($archive, $token, signAs: $path.'/1.0.3/archive')->assertUnauthorized();
        $this->withServerVariables(['HTTP_RANGE' => 'bytes=0-5']);
        $this->getSigned($archive, $token)->assertBadRequest();
        $this->withServerVariables([]);
        $this->getSigned($path.'?url=other', $token)->assertBadRequest();
        $this->getSigned('/wallet/v1/updates/other', $token)->assertNotFound();
        $this->getSigned($path.'/1.0.2-dev.'.str_repeat('a', 40).'/archive', $token)->assertNotFound();
        $this->access->revokeChannel($this->owner, $this->method, $this->code());
        $this->getSigned($path, $token)->assertUnauthorized();
        $this->getSigned($archive, $token)->assertUnauthorized();
        $this->assertDatabaseMissing('crypto_wallet_access_logs', ['operation' => 'update-archive']);
    }

    public function test_wallet_updates_never_serve_dev_or_continue_after_a_merchant_assignment_is_removed(): void
    {
        $this->useMainnetMethod();
        $token = $this->pair($this->merchant)['token'];
        config(['wallet-release.channel' => 'dev', 'wallet-release.branch' => 'dev']);
        $path = '/wallet/v1/updates/win32-x64';
        $this->getSigned($path, $token)->assertNoContent();
        $this->getSigned($path.'/1.0.2/archive', $token)->assertNotFound();
        $this->method->assignedMerchants()->detach($this->merchant->id);
        $this->getSigned($path, $token)->assertForbidden();
        $this->getSigned($path.'/1.0.2/archive', $token)->assertUnauthorized();
    }

    public function test_assignment_removal_stops_old_device_and_owner_can_recover_history_with_new_explicit_grant(): void
    {
        $this->useMainnetMethod();
        $request = $this->prepare($this->merchant);
        $session = $this->pair($this->merchant);
        $this->method->assignedMerchants()->detach($this->merchant->id);
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertForbidden();
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'invalidated']);
        $new = $this->pair($this->merchant);
        $this->getSigned('/wallet/v1/addresses?binding='.$new['binding']['ref'], $new['token'])
            ->assertJsonPath('items.0.address', $request->cryptoAddress->address);
        $this->method->assignedMerchants()->attach($this->merchant);
        $this->getSigned('/wallet/v1/bindings', $new['token'])->assertForbidden();
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertUnauthorized();
    }

    #[TestWith(['bitcoin-testnet', 'BTC', 'vout:0'])]
    #[TestWith(['litecoin-testnet', 'LTC', 'vout:1'])]
    #[TestWith(['ethereum-sepolia', 'ETH', 'native:0'])]
    #[TestWith(['ethereum-sepolia', 'USDT', 'log:1'])]
    #[TestWith(['tron-shasta', 'USDT', 'log:0'])]
    public function test_repairing_a_detached_merchant_for_history_never_allows_sweep_checks(string $network, string $asset, string $position): void
    {
        $this->useTestnetMethod($network, $asset);
        $this->credit($this->prepare($this->merchant), $position);
        $other = Merchant::create(['name' => 'Still assigned', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $this->credit($this->prepare($other), $position);
        $active = $this->pair($other);
        $activeRef = $this->getSigned('/wallet/v1/addresses?binding='.$active['binding']['ref'], $active['token'])
            ->assertOk()->json('items.0.ref');

        $this->method->assignedMerchants()->detach($this->merchant->id);
        [$token, $ref] = $this->sweepSession();

        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()->assertJsonPath('item.credited', true);
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable()->assertJsonMissingPath('proofs');
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable()->assertJsonMissingPath('proofs');
        $this->getSigned($this->automaticPath($activeRef), $token)->assertNotFound();
        $this->getSigned($this->automaticPath($activeRef), $active['token'])->assertOk()->assertJsonCount(1, 'proofs');
        $this->assertDatabaseCount('crypto_ledger_entries', 2);
        Http::assertNothingSent();
    }

    public function test_expiry_rotation_and_channel_revocation_invalidate_devices_and_pending_codes(): void
    {
        $this->useMainnetMethod();
        $pending = $this->issue($this->merchant);
        $this->travel(301)->seconds();
        $this->exchange($pending['code'])->assertUnauthorized();
        $one = $this->pair($this->merchant);
        $two = $this->pair($this->merchant);
        $this->getSigned('/wallet/v1/bindings', $one['token'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $two['token'])->assertOk();
        $other = $this->issue($this->merchant);
        $this->assertSame(2, $this->access->revoke($this->owner, $this->method, $this->code()));
        $this->exchange($other['code'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $two['token'])->assertUnauthorized();
        $last = $this->pair($this->merchant);
        $this->travel(31)->days();
        $this->getSigned('/wallet/v1/bindings', $last['token'])->assertUnauthorized();
    }

    public function test_selective_revocation_does_not_disrupt_another_merchant_using_the_same_channel(): void
    {
        $this->useMainnetMethod();
        $other = Merchant::create(['name' => 'Second merchant', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $a = $this->pair($this->merchant);
        $b = $this->pair($other);
        $pending = $this->issue($this->merchant);
        $this->assertSame(2, $this->access->revoke($this->owner, $this->method, $this->code(), $this->merchant->id));
        $this->getSigned('/wallet/v1/bindings', $a['token'])->assertUnauthorized();
        $this->exchange($pending['code'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $b['token'])->assertOk();
    }

    public function test_merchant_suspension_revokes_only_its_offline_devices_and_pending_codes_on_a_shared_channel(): void
    {
        $this->useMainnetMethod();
        $other = Merchant::create(['name' => 'Second merchant', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $session = $this->pair($this->merchant);
        $pending = $this->issue($this->merchant);
        $unaffected = $this->pair($other);

        $this->merchant->update(['status' => false]);
        $this->merchant->update(['status' => true]);

        $this->assertSame(2, DB::table('crypto_wallet_access_logs')->where('merchant_id', $this->merchant->id)
            ->where('operation', 'invalidated')->count());
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertUnauthorized();
        $this->exchange($pending['code'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $unaffected['token'])->assertOk();
    }

    public function test_restoring_a_merchant_does_not_reactivate_a_wallet_token_or_pending_code(): void
    {
        $this->useMainnetMethod();
        $session = $this->pair($this->merchant);
        $pending = $this->issue($this->merchant);

        $this->merchant->delete();
        $this->merchant->restore();

        $this->assertDatabaseMissing('crypto_wallet_devices', ['merchant_id' => $this->merchant->id, 'revoked_at' => null]);
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertUnauthorized();
        $this->exchange($pending['code'])->assertUnauthorized();
    }

    public function test_deleting_a_shared_payment_method_revokes_all_its_grants_even_after_restoration(): void
    {
        $this->useMainnetMethod();
        $other = Merchant::create(['name' => 'Second merchant', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $session = $this->pair($this->merchant);
        $channel = $this->pairChannel();
        $pending = $this->issue($other);
        $this->method->update(['is_active' => false]);
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertOk();

        $this->method->delete();
        $this->method->restore();

        $this->assertSame(3, DB::table('crypto_wallet_devices')->where('payment_method_id', $this->method->id)
            ->whereNotNull('revoked_at')->whereNull('code_hash')->whereNull('token_hash')->count());
        $this->getSigned('/wallet/v1/bindings', $channel['token'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertUnauthorized();
        $this->exchange($pending['code'])->assertUnauthorized();
    }

    public function test_inconsistent_allocation_snapshot_never_reaches_the_device(): void
    {
        $this->useMainnetMethod();
        $request = $this->prepare($this->merchant);
        DB::table('crypto_address_allocations')->where('id', $request->cryptoAddress->crypto_address_allocation_id)
            ->update(['public_config_snapshot' => '{}']);
        $session = $this->pair($this->merchant);
        $this->getSigned('/wallet/v1/addresses?binding='.$session['binding']['ref'], $session['token'])
            ->assertStatus(422)->assertDontSee($request->cryptoAddress->address);
        $this->assertDatabaseCount('crypto_wallet_changes', 0);
    }

    public function test_credited_evidence_uses_integer_units_and_loss_of_confirmation_is_visible_without_reposting(): void
    {
        $this->useMainnetMethod();
        SystemConfig::set('crypto.evm_min_confirmations.ethereum-mainnet', '12');
        $request = $this->prepare($this->merchant);
        [$event, $balance] = $this->credit($request, 'native:0');
        $session = $this->pair($this->merchant);
        $path = '/wallet/v1/addresses?binding='.$session['binding']['ref'];
        $page = $this->getSigned($path, $session['token'])->assertOk()->assertJsonPath('items.0.credited', true)
            ->assertJsonPath('items.0.review', false)->assertJsonPath('items.0.evidence.0.units', $request->due_units)
            ->assertJsonPath('items.0.evidence.0.position', 'native:0')->json();
        $this->getSigned($this->checkPath($page['items'][0]['ref']), $session['token'])->assertUnprocessable();
        $event->update(['confirmed_at' => null]);
        $this->getSigned($path.'&cursor='.$page['cursor'], $session['token'])->assertOk()
            ->assertJsonPath('items.0.review', true)->assertJsonCount(0, 'items.0.evidence');
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertSame('0', $balance->refresh()->balance_units);
    }

    /** @return array{CryptoChainEvent,CryptoAssetBalance} */
    private function credit(CryptoPaymentRequest $request, string $position, ?string $units = null): array
    {
        $request->order->update(['paid_at' => now(), 'status' => 'paid']);
        $request->update(['credited_at' => now(), 'status' => 'credited']);
        $balance = CryptoAssetBalance::factory()->create(['merchant_id' => $request->merchant_id, 'network' => $request->network, 'asset' => $request->asset]);
        CryptoLedgerEntry::factory()->create([
            'merchant_id' => $request->merchant_id, 'order_id' => $request->order_id, 'network' => $request->network, 'asset' => $request->asset,
            'crypto_payment_request_id' => $request->id, 'crypto_asset_balance_id' => $balance->id,
            'gross_units' => $request->due_units, 'fee_units' => $request->fee_units, 'amount_units' => $request->net_units,
            'balance_before_units' => '0', 'balance_after_units' => $request->net_units, 'fee_snapshot' => $request->quote_snapshot,
        ]);

        return [$this->deposit($request, $position, $units), $balance];
    }

    private function deposit(CryptoPaymentRequest $request, string $position, ?string $units = null): CryptoChainEvent
    {
        return CryptoChainEvent::factory()->create([
            'merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id, 'network' => $request->network,
            'asset' => $request->asset, 'event_position' => $position, 'amount_units' => $units ?? $request->due_units,
            'block_height' => 100, 'verified_at' => now(), 'confirmed_at' => now(),
            'block_hash' => match (true) {
                str_starts_with($request->network, 'ethereum-') => '0x'.hash('sha256', 'block 100'),
                str_starts_with($request->network, 'tron-') => sprintf('%016x', 100).str_repeat('d', 48),
                default => hash('sha256', 'block 100'),
            },
        ]);

    }

    public function test_unsigned_requests_are_denied_and_pair_attempts_are_throttled(): void
    {
        $this->get(self::ORIGIN.'/wallet/v1/bindings')->assertUnauthorized();
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->exchange(bin2hex(random_bytes(32)))->assertUnauthorized();
        }
        $this->exchange(bin2hex(random_bytes(32)))->assertTooManyRequests();
        $this->assertDatabaseCount('crypto_wallet_devices', 0);
    }

    #[TestWith(['bitcoin-mainnet', self::BTC_GENESIS])]
    #[TestWith(['bitcoin-testnet', self::TESTNET_3])]
    #[TestWith(['litecoin-mainnet', '12a765e31ffd4059bada1e25190f6e98c99d9714d334efa41a195a7e7e04bfe2'])]
    #[TestWith(['litecoin-testnet', '4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0'])]
    public function test_sweep_check_requires_fresh_utxo_evidence_and_keeps_the_existing_ledger(string $network, string $genesis): void
    {
        $this->useUtxoMethod($network, $genesis);
        $request = $this->prepare($this->merchant);
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $denied = bin2hex(random_bytes(16));
        $this->getSigned($path, $token, $denied)->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
        [$event, $balance] = $this->credit($request, 'vout:12');
        $this->getSigned($path, $token, $denied)->assertUnauthorized();
        $nonce = bin2hex(random_bytes(16));
        $expected = $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()
            ->assertJsonMissingPath('proofs')->assertJsonMissingPath('minimum_confirmations')->json();
        $this->getSigned($path, $token, $nonce)->assertOk()->assertExactJson($expected + [
            'minimum_confirmations' => $network === 'litecoin-mainnet' ? 12 : 6,
            'proofs' => [['tx_hash' => $event->transaction_hash, 'position' => 'vout:12', 'height' => 100, 'block_hash' => $event->block_hash]],
        ])
            ->assertJsonPath('item.evidence.0.position', 'vout:12')->assertJsonPath('item.evidence.0.units', $request->due_units);
        $this->getSigned($path, $token, $nonce)->assertUnauthorized();
        $this->getSigned($path, $token, signAs: $this->checkPath($ref, str_repeat('c', 64)))->assertUnauthorized();
        $this->getSigned($path.'&merchant_id=4', $token)->assertBadRequest();
        $this->getSigned('/wallet/v1/sweep-check/'.$ref, $token)->assertBadRequest();
        $this->getSigned($this->checkPath($ref, 'plaintext'), $token)->assertBadRequest();

        $event->update(['confirmed_at' => null]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'sweep-denied', 'item_count' => 0]);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'sweep-check', 'item_count' => 1]);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertSame('0', $balance->refresh()->balance_units);
        Http::assertNothingSent();
    }

    #[TestWith(['bitcoin-testnet', 'BTC', 'vout:0'])]
    #[TestWith(['litecoin-testnet', 'LTC', 'vout:1'])]
    #[TestWith(['ethereum-sepolia', 'ETH', 'native:0'])]
    #[TestWith(['ethereum-sepolia', 'USDT', 'log:1'])]
    #[TestWith(['tron-shasta', 'USDT', 'log:0'])]
    public function test_automatic_check_only_returns_the_existing_proof_for_an_exact_on_time_credit(string $network, string $asset, string $position): void
    {
        $this->useTestnetMethod($network, $asset);
        $request = $this->prepare($this->merchant);
        [$event] = $this->credit($request, $position);
        [$token, $ref] = $this->sweepSession();
        $path = $this->automaticPath($ref);
        $manual = $this->getSigned($this->checkPath($ref), $token)->assertOk()->json();

        $this->getSigned($path, $token)->assertOk()->assertExactJson($manual);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'auto-sweep-check', 'item_count' => 1]);
        $event->update(['block_time' => $request->expires_at->addSecond()]);
        $this->getSigned($path, $token)->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'auto-sweep-denied', 'item_count' => 0]);
        $event->update(['block_time' => $request->created_at->copy()->subSecond()]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $event->update(['block_time' => $request->expires_at]);
        $this->getSigned($path, $token)->assertOk();
        DB::table('crypto_ledger_entries')->where('order_id', $request->order_id)->update(['gross_units' => '1']);
        DB::table('crypto_chain_events')->where('id', $event->id)->update(['amount_units' => '1']);
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        Http::assertNothingSent();
    }

    public function test_automatic_flag_is_covered_by_the_signature_and_returns_422_for_a_mainnet_credit(): void
    {
        $this->useUtxoMethod();
        $this->credit($this->prepare($this->merchant), 'vout:0');
        [$token, $ref] = $this->sweepSession();
        $path = $this->automaticPath($ref);
        $manual = $this->checkPath($ref);

        $this->getSigned($path, $token, signAs: $manual)->assertUnauthorized();
        $this->getSigned($manual, $token, signAs: $path)->assertUnauthorized();
        $this->getSigned($manual.'&automatic=1', $token)->assertBadRequest();
        $this->getSigned($path.'&automatic=1', $token)->assertBadRequest();
        $this->getSigned(str_replace('automatic=1', 'automatic=0', $path), $token)->assertBadRequest();
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->getSigned($manual, $token)->assertOk();
    }

    #[TestWith(['bitcoin-mainnet', 'BTC', 'vout:0', 'btc', 'utxo', 6])]
    #[TestWith(['litecoin-mainnet', 'LTC', 'vout:2', 'ltc', 'utxo', 12])]
    #[TestWith(['ethereum-mainnet', 'ETH', 'native:0', 'eth', 'evm', 12])]
    #[TestWith(['ethereum-mainnet', 'USDT', 'log:1', 'usdt_erc20', 'evm', 12])]
    #[TestWith(['tron-mainnet', 'USDT', 'log:0', 'usdt_trc20', 'tron', 20])]
    public function test_mainnet_proofs_require_independent_owner_asset_and_emergency_authorization(
        string $network, string $asset, string $position, string $slug, string $family, int $depth,
    ): void {
        $this->useMainnetMethod($network, $asset);
        $this->credit($this->prepare($this->merchant), $position);
        [$token, $ref] = $this->sweepSession();
        $manual = $this->checkPath($ref);
        $automatic = $this->automaticPath($ref);
        $this->getSigned($manual, $token)->assertUnprocessable();
        $this->getSigned($automatic, $token)->assertUnprocessable();
        SystemConfig::set('crypto.mainnet_sweep_enabled', true);
        $this->getSigned($manual, $token)->assertUnprocessable();
        $this->allowMainnetSweep($slug, automatic: false);
        $result = $this->getSigned($manual, $token)->assertOk()->assertJsonPath('minimum_confirmations', $depth)
            ->assertJsonPath('proofs.0.position', $position)->json();
        if ($family !== 'utxo') {
            $this->assertSame(CryptoNetworkPolicy::USDT[$network], $result['token_contract']);
            $contract = app(CryptoAssetRegistry::class)->addressKey($network, $result['token_contract']);
            $this->getSigned($this->checkPath($ref, $contract), $token)->assertUnprocessable();
        }
        if ($family === 'tron') {
            $this->assertSame(CryptoNetworkPolicy::GENESIS['tron-mainnet'], $result['genesis_hash']);
        }
        $this->getSigned($automatic, $token)->assertUnprocessable();
        $this->allowMainnetSweep($slug);
        SystemConfig::set('crypto.mainnet_checkout_enabled', false);
        $this->getSigned($automatic, $token)->assertOk()->assertExactJson($result);
        foreach (['mainnet_sweep_enabled', 'mainnet_sweep.'.$slug, 'sweep_paused'] as $switch) {
            SystemConfig::set('crypto.'.$switch, $switch === 'sweep_paused');
            $this->getSigned($manual, $token)->assertUnprocessable();
            $this->getSigned($automatic, $token)->assertUnprocessable();
            $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()->assertJsonMissingPath('proofs');
            SystemConfig::set('crypto.'.$switch, $switch !== 'sweep_paused');
        }
        SystemConfig::set('crypto.'.$family.'_min_confirmations.'.$network, (string) ($depth - 1));
        $this->getSigned($manual, $token)->assertUnprocessable();
        $this->getSigned($automatic, $token)->assertUnprocessable();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        Http::assertNothingSent();
    }

    public function test_merchant_mainnet_devices_need_explicit_manual_and_automatic_consent_even_when_site_switches_are_on(): void
    {
        $this->useMerchantOwner();
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->credit($this->prepare($this->merchant), 'vout:0');
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($this->method, $this->merchant->id));
        $this->allowMainnetSweep('btc');
        $status = '/wallet/v1/bindings?automatic=1';
        $reader = $this->pair($this->merchant);
        $ref = $this->getSigned('/wallet/v1/addresses?binding='.$reader['binding']['ref'], $reader['token'])
            ->assertOk()->json('items.0.ref');
        $this->getSigned($status, $reader['token'])->assertOk()->assertJsonPath('automatic', 'denied');
        $this->getSigned($this->checkPath($ref), $reader['token'])->assertUnprocessable()->assertJsonMissingPath('proofs');
        $this->getSigned($this->automaticPath($ref), $reader['token'])->assertUnprocessable()->assertJsonMissingPath('proofs');

        $manual = $this->pairChannel(allowAutomatic: false);
        $this->getSigned($status, $manual['token'])->assertOk()->assertJsonPath('automatic', 'denied');
        $this->getSigned($this->checkPath($ref), $manual['token'])->assertOk()->assertJsonCount(1, 'proofs');
        $this->getSigned($this->automaticPath($ref), $manual['token'])->assertUnprocessable();

        $automatic = $this->pairChannel();
        $this->getSigned($status, $automatic['token'])->assertOk()->assertJsonPath('automatic', 'ready');
        $this->getSigned($this->automaticPath($ref), $automatic['token'])->assertOk()->assertJsonCount(1, 'proofs');
        $this->allowMainnetSweep('btc', automatic: false);
        $this->getSigned($status, $automatic['token'])->assertOk()->assertJsonPath('automatic', 'paused');
        $this->getSigned($this->automaticPath($ref), $automatic['token'])->assertUnprocessable();
        $this->getSigned($this->checkPath($ref), $automatic['token'])->assertOk();

        $this->access->pairChannel($this->owner, $this->method, $this->code(), true);
        $this->getSigned($status, $automatic['token'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $reader['token'])->assertOk();
        $this->assertDatabaseHas('crypto_wallet_access_logs', [
            'operation' => 'disable-automatic', 'merchant_id' => $this->merchant->id, 'item_count' => 1,
        ]);
    }

    public function test_platform_sweeps_require_a_verified_release_and_independent_automatic_consent_without_deployment_pins(): void
    {
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->setCryptoSettings([
            'crypto.webhook_base_url' => 'https://hook.example.test', 'crypto.history_max_head_age_seconds' => '3600',
            'crypto.api_key' => 'local-test-only', 'crypto.mainnet_hmac_secret' => 'fake-mainnet-local-testing-only',
        ]);
        $request = $this->prepare($this->merchant, mockRelease: false);
        $this->credit($request, 'vout:0');
        [$token, $ref] = $this->sweepSession();
        $this->allowMainnetSweep('btc');

        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable()->assertJsonMissingPath('proofs');
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable()->assertJsonMissingPath('proofs');
        $other = Merchant::create(['name' => 'Other merchant', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $this->mockPlatformWalletRelease();
        $this->getSigned($this->checkPath($ref), $token)->assertOk();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();

        $manual = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true), true, flags: JSON_THROW_ON_ERROR);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnauthorized();
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'disable-automatic', 'item_count' => 1]);
        $token = $this->exchange($manual['code'])->assertOk()->json('token');
        $this->getSigned($this->checkPath($ref), $token)->assertOk()->assertJsonCount(1, 'proofs');
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        Http::assertNothingSent();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_signed_automatic_status_distinguishes_a_pause_from_revocation_without_issuing_any_proofs(bool $merchantOwned): void
    {
        if ($merchantOwned) {
            $this->useMerchantOwner();
        }
        $this->useMainnetMethod();
        $this->allowMainnetSweep('eth');
        $this->mockPlatformWalletRelease();
        $device = $this->pairChannel();
        $token = $device['token'];
        $path = '/wallet/v1/bindings?automatic=1';
        $bindings = ['bindings' => [$device['binding']]];
        $this->getSigned('/wallet/v1/bindings', $token)->assertExactJson($bindings);
        $this->getSigned($path, $token, signAs: '/wallet/v1/bindings')->assertUnauthorized();
        $this->getSigned($path.'&automatic=1', $token)->assertBadRequest();
        $this->getSigned('/wallet/v1/bindings?automatic=0', $token)->assertBadRequest();
        $nonce = bin2hex(random_bytes(16));
        $this->getSigned($path, $token, $nonce)->assertOk()->assertExactJson($bindings + ['automatic' => 'ready']);
        $this->getSigned($path, $token, $nonce)->assertUnauthorized();
        foreach (['mainnet_sweep_enabled', 'mainnet_sweep.eth', 'mainnet_platform_automatic_enabled', 'sweep_paused'] as $switch) {
            SystemConfig::set('crypto.'.$switch, $switch === 'sweep_paused');
            $this->getSigned($path, $token)->assertOk()->assertExactJson($bindings + ['automatic' => 'paused']);
            SystemConfig::set('crypto.'.$switch, $switch !== 'sweep_paused');
        }
        $this->mockPlatformWalletRelease('0.9.4');
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('automatic', 'paused');
        $this->mockPlatformWalletRelease();
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('automatic', 'paused');
        $this->access->resumeChannel($this->owner, $this->method, $this->code());
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('automatic', 'ready');
        $this->access->revokeChannel($this->owner, $this->method, $this->code());
        $this->getSigned($path, $token)->assertUnauthorized();
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'auto-status-paused']);
        $this->assertDatabaseMissing('crypto_wallet_access_logs', ['operation' => 'auto-sweep-check']);
        Http::assertNothingSent();
    }

    public function test_automatic_status_denies_readers_manual_channels_and_multiple_device_keys(): void
    {
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->allowMainnetSweep('btc');
        $this->mockPlatformWalletRelease();
        $path = '/wallet/v1/bindings?automatic=1';
        $reader = $this->pair($this->merchant);
        $this->getSigned($path, $reader['token'])->assertOk()->assertJsonPath('automatic', 'denied');
        $manual = $this->pairChannel(allowAutomatic: false);
        $this->getSigned($path, $manual['token'])->assertOk()->assertJsonPath('automatic', 'denied');
        $this->key = sodium_crypto_sign_keypair();
        $automatic = $this->pairChannel();
        $this->getSigned($path, $automatic['token'])->assertOk()->assertJsonPath('automatic', 'denied');
        $this->getSigned('/wallet/v1/bindings', $automatic['token'])->assertOk()->assertJsonMissingPath('automatic');
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'auto-status-denied', 'merchant_id' => null]);
    }

    public function test_channel_pairing_tracks_only_current_assignments_and_restarts_pagination_without_another_approval(): void
    {
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->allowMainnetSweep('btc');
        $this->method->assignedMerchants()->detach($this->merchant->id);
        $this->mockPlatformWalletRelease();
        $device = $this->pairChannel();
        $token = $device['token'];
        $addresses = '/wallet/v1/addresses?binding='.$device['binding']['ref'];
        $path = $addresses.'&limit=1';
        $empty = $this->getSigned($path, $token)->assertOk()->assertJsonCount(0, 'items')->json('cursor');

        $this->method->assignedMerchants()->attach($this->merchant);
        $this->credit($this->prepare($this->merchant, mockRelease: false), 'vout:0');
        $other = Merchant::create(['name' => 'New merchant', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $this->credit($this->prepare($other, mockRelease: false), 'vout:1');
        $this->getSigned($path.'&cursor='.$empty, $token)->assertConflict();
        $first = $this->getSigned($path, $token)->assertOk()->assertJsonPath('has_more', true)
            ->assertJsonPath('items.0.merchant_id', (string) $this->merchant->id)->json();
        $next = $path.'&cursor='.$first['cursor'];
        $second = $this->getSigned($next, $token)->assertOk()->assertJsonPath('has_more', false)
            ->assertJsonPath('items.0.merchant_id', (string) $other->id)->json('items.0');
        $this->getSigned($this->automaticPath($second['ref']), $token)->assertOk()
            ->assertJsonPath('binding.merchant_id', 'channel')->assertJsonPath('proofs.0.position', 'vout:1');
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'auto-sweep-check', 'merchant_id' => $other->id]);

        $this->method->assignedMerchants()->detach($other->id);
        $this->getSigned($next, $token)->assertConflict();
        $this->getSigned($this->automaticPath($second['ref']), $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$second['ref'], $token)->assertUnprocessable();
        $this->getSigned($this->checkPath($first['items'][0]['ref']), $token)->assertOk()->assertJsonPath('proofs.0.position', 'vout:0');

        $this->method->assignedMerchants()->attach($other);
        $this->getSigned($this->checkPath($second['ref']), $token)->assertUnprocessable();
        $fresh = $this->getSigned($addresses, $token)->assertOk()->assertJsonCount(2, 'items')->json('items.1');
        $this->assertNotSame($second['assignment_id'], $fresh['assignment_id']);
        $this->assertSame($second['request_ref'], $fresh['request_ref']);
        $this->assertGreaterThan($second['version'], $fresh['version']);
        $this->getSigned($this->automaticPath($fresh['ref']), $token)->assertOk();

        // A pivot alone cannot keep another operator's merchant in this channel.
        $foreign = User::factory()->create(['merchant_id' => null, 'is_super_admin' => false]);
        DB::table('merchants')->where('id', $other->id)->update(['owner_id' => $foreign->id]);
        $this->getSigned($this->automaticPath($fresh['ref']), $token)->assertUnprocessable();
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('has_more', false)
            ->assertJsonPath('items.0.merchant_id', (string) $this->merchant->id);
        $this->assertDatabaseCount('crypto_wallet_devices', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 2);
        Http::assertNothingSent();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_replacement_immediately_invalidates_channel_and_read_only_access_before_new_key_activation(bool $merchantOwned): void
    {
        if ($merchantOwned) {
            $this->useMerchantOwner();
        }
        $this->useMainnetMethod('ethereum-mainnet', 'ETH');
        $unrelated = $this->pairChannel();
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->allowMainnetSweep('btc');
        $this->credit($this->prepare($this->merchant), 'vout:0');
        [$token, $ref] = $this->sweepSession();
        $reader = $this->pair($this->merchant);
        $readCode = $this->issue($this->merchant);
        $pending = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true, allowAutomatic: true), true, flags: JSON_THROW_ON_ERROR);
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $replacement = json_decode($this->access->pairChannel(
            $this->owner, $this->method, $this->code(), true, allowAutomatic: true, replaceDevice: true,
        ), true, flags: JSON_THROW_ON_ERROR);
        $this->assertDatabaseHas('crypto_wallet_access_logs', ['operation' => 'replace-device', 'item_count' => 4]);
        $this->getSigned($this->checkPath($ref), $token)->assertUnauthorized();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $reader['token'])->assertUnauthorized();
        $this->exchange($readCode['code'])->assertUnauthorized();
        $this->exchange($pending['code'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $unrelated['token'])->assertOk();
        $this->key = sodium_crypto_sign_keypair();
        $session = $this->exchange($replacement['code'])->assertOk()->json();
        $this->getSigned($this->checkPath($ref), $session['token'])->assertOk();
        $this->getSigned($this->automaticPath($ref), $session['token'])->assertOk();
        $devices = $this->access->channelDevices($this->owner, $this->method);
        $this->assertSame(['paired', 'revoked', 'revoked'], array_column($devices, 'status'));
        $this->assertSame(hash('sha256', sodium_crypto_sign_publickey($this->key)), $devices[0]['fingerprint']);
        $this->assertNotNull($devices[0]['last_seen_at']);
        foreach (['public_key', 'code_hash', 'token_hash', 'binding_hash'] as $column) {
            $this->assertArrayNotHasKey($column, $devices[0]);
        }
        $this->key = sodium_crypto_sign_keypair();
        $renewed = $this->pairChannel();
        $this->getSigned($this->automaticPath($ref), $renewed['token'])->assertOk();
        $this->assertDatabaseMissing('crypto_wallet_devices', ['token_hash' => hash('sha256', $session['token'])]);
        $this->assertSame(1, DB::table('crypto_wallet_devices')->where('payment_method_id', $this->method->id)->whereNull('revoked_at')->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_channel_authorization_mode_cannot_be_changed_on_either_a_pending_code_or_a_paired_device(bool $merchantOwned): void
    {
        if ($merchantOwned) {
            $this->useMerchantOwner();
        }
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->allowMainnetSweep('btc');
        $this->credit($this->prepare($this->merchant), 'vout:0');
        $package = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true), true, flags: JSON_THROW_ON_ERROR);
        $devices = DB::table('crypto_wallet_devices')->where('merchant_id', $this->method->merchant_id)->whereNull('revoked_at');
        $this->assertSame(1, $devices->update(['sweep_mode' => 'automatic']));
        $this->exchange($package['code'])->assertForbidden();
        $this->assertFalse($devices->exists());

        $session = $this->pairChannel(allowAutomatic: false);
        $ref = $this->getSigned('/wallet/v1/addresses?binding='.$session['binding']['ref'], $session['token'])->assertOk()->json('items.0.ref');
        $this->getSigned($this->automaticPath($ref), $session['token'])->assertUnprocessable();
        $this->getSigned($this->checkPath($ref), $session['token'])->assertOk();
        $this->assertSame(1, $devices->update(['sweep_mode' => 'automatic']));
        $this->getSigned($this->automaticPath($ref), $session['token'])->assertForbidden();
        $this->getSigned($this->checkPath($ref), $session['token'])->assertUnauthorized();
        $this->assertFalse($devices->exists());
    }

    public function test_channel_device_cannot_survive_a_template_mismatch(): void
    {
        $this->useMainnetMethod();
        $device = $this->pairChannel();
        $template = $this->method->configMap;
        $this->method->configMap()->update(['payment_config_tag' => 'different_template']);
        $this->getSigned('/wallet/v1/bindings', $device['token'])->assertForbidden();
        $this->method->configMap()->update(['payment_config_tag' => $template->payment_config_tag]);
        $this->getSigned('/wallet/v1/bindings', $device['token'])->assertUnauthorized();
    }

    public function test_channel_device_name_is_an_optional_owner_label_and_never_sent_to_the_wallet(): void
    {
        $this->useMainnetMethod();
        $label = str_repeat('机', 64);
        $package = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true, deviceName: $label),
            true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['origin', 'code', 'binding'], array_keys($package));
        $this->assertArrayNotHasKey('device_name', $package['binding']);
        $session = $this->exchange($package['code'])->assertOk()->assertJsonMissingPath('device_name')->json();
        $this->assertSame($label, $this->access->channelDevices($this->owner, $this->method)[0]['device_name']);
        foreach ([$label.'机', "Mac\nOffice", "Office\u{2028}Wallet", "Office\u{202e}Wallet"] as $invalid) {
            try {
                $this->access->pairChannel($this->owner, $this->method, $this->code(), true, replaceDevice: true, deviceName: $invalid);
                $this->fail('Invalid labels must not replace a working device.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('device_name', $error->errors());
            }
        }
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertOk();
        $this->access->pairChannel($this->owner, $this->method, $this->code(), true, replaceDevice: true, deviceName: ' Office ');
        $devices = $this->access->channelDevices($this->owner, $this->method);
        $this->assertSame(['Office', $label], array_column($devices, 'device_name'));
        $this->assertSame(['pending', 'revoked'], array_column($devices, 'status'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_only_paired_mainnet_channel_devices_remain_valid_after_thirty_days(bool $merchantOwned): void
    {
        if ($merchantOwned) {
            $this->useMerchantOwner();
        }
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->allowMainnetSweep('btc');
        $this->credit($this->prepare($this->merchant), 'vout:0');
        $package = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true), true, flags: JSON_THROW_ON_ERROR);
        $this->travel(301)->seconds();
        $this->exchange($package['code'])->assertUnauthorized();
        $session = $this->pairChannel();
        $this->assertArrayHasKey('expires_at', $session);
        $this->assertNull($session['expires_at']);
        $reader = $this->pair($this->merchant);
        $this->assertNotNull($reader['expires_at']);
        $this->travel(366)->days();
        $this->getSigned('/wallet/v1/bindings', $reader['token'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertOk();
        $item = $this->getSigned('/wallet/v1/addresses?binding='.$session['binding']['ref'], $session['token'])->assertOk()->json('items.0');
        $this->getSigned($this->checkPath($item['ref']), $session['token'])->assertOk();
        $this->getSigned($this->automaticPath($item['ref']), $session['token'])->assertOk();
        $this->assertSame(1, $this->access->revoke($this->owner, $this->method, $this->code()));
        $this->getSigned('/wallet/v1/bindings', $session['token'])->assertUnauthorized();
    }

    public function test_a_missing_expiry_cannot_extend_an_unredeemed_code_or_a_merchant_session(): void
    {
        $this->useMainnetMethod();
        $pending = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true), true, flags: JSON_THROW_ON_ERROR);
        $reader = $this->pair($this->merchant);
        DB::table('crypto_wallet_devices')->update(['expires_at' => null]);
        $this->exchange($pending['code'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $reader['token'])->assertUnauthorized();
    }

    public function test_channel_emergency_pause_preserves_read_access_and_requires_the_owner_to_resume_the_same_device(): void
    {
        $this->useMainnetMethod('ethereum-mainnet', 'ETH');
        $this->allowMainnetSweep('eth');
        $this->credit($this->prepare($this->merchant), 'native:0');
        [$token, $ref] = $this->sweepSession();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $pending = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true, allowAutomatic: true), true, flags: JSON_THROW_ON_ERROR);
        $super = User::factory()->create(['is_super_admin' => true, 'merchant_id' => null, 'status' => true]);
        $super->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $code = app(AppAuthentication::class)->getCurrentCode($super, $super->getAppAuthenticationSecret());
        $this->assertSame(1, $this->access->pauseChannel($super, $this->method, $code));
        $this->exchange($pending['code'])->assertUnauthorized();
        $this->getSigned('/wallet/v1/bindings', $token)->assertOk();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable()->assertJsonMissingPath('proofs');
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable()->assertJsonMissingPath('proofs');
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($this->method, $this->merchant->id));
        $this->assertFalse($this->access->canResumeChannel($super, $this->method));
        $this->assertTrue($this->access->canResumeChannel($this->owner, $this->method));
        $paused = $this->access->channelDevices($this->owner, $this->method)[0];
        $this->assertSame('paused', $paused['status']);
        $this->assertNull($paused['expires_at']);
        try {
            $this->access->resumeChannel($super, $this->method, $code);
            $this->fail('Only the original owner can resume signing.');
        } catch (AuthorizationException) {
            $this->assertNotNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        }
        try {
            $this->access->resumeChannel($this->owner, $this->method, 'invalid');
            $this->fail('An invalid authenticator code cannot resume signing.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('mfa_code', $error->errors());
        }
        try {
            $this->access->pairChannel($this->owner, $this->method, $this->code(), true);
            $this->fail('Ordinary code issuance cannot silently unpause a paired device.');
        } catch (ValidationException) {
            $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        }
        $this->access->resumeChannel($this->owner, $this->method, $this->code());
        $this->assertDatabaseHas('crypto_wallet_access_logs', [
            'operation' => 'resume-channel', 'actor_id' => $this->owner->id, 'device_id' => $paused['id'],
        ]);
        $this->getSigned($this->checkPath($ref), $token)->assertOk();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $this->assertFalse($this->access->canResumeChannel($this->owner, $this->method));
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        $code = app(AppAuthentication::class)->getCurrentCode($super, $super->getAppAuthenticationSecret());
        $this->assertSame(1, $this->access->revokeChannel($super, $this->method, $code));
        $this->getSigned($this->checkPath($ref), $token)->assertUnauthorized();
        $this->assertFalse($this->access->canResumeChannel($this->owner, $this->method));
        try {
            $this->access->resumeChannel($this->owner, $this->method, $this->code());
            $this->fail('Resuming cannot restore a revoked device.');
        } catch (ValidationException) {
            $this->assertNotNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        }
        [$renewed, $current] = $this->sweepSession();
        $this->getSigned($this->checkPath($current), $renewed)->assertOk();
        $this->getSigned($this->checkPath($ref), $token)->assertUnauthorized();
        $this->assertTrue(CryptoNetworkPolicy::allowsCheckout($this->method, $this->merchant->id));
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_paused_device_replacement_rejects_the_old_key_and_cannot_restore_automatic_sweeps(): void
    {
        $this->useMainnetMethod('bitcoin-mainnet', 'BTC');
        $this->allowMainnetSweep('btc');
        $this->credit($this->prepare($this->merchant), 'vout:0');
        [$token, $ref] = $this->sweepSession();
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        $replacement = json_decode($this->access->pairChannel(
            $this->owner, $this->method, $this->code(), true, replaceDevice: true,
        ), true, flags: JSON_THROW_ON_ERROR);
        $this->getSigned('/wallet/v1/bindings', $token)->assertUnauthorized();
        $this->key = sodium_crypto_sign_keypair();
        $next = $this->exchange($replacement['code'])->assertOk()->json('token');
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        $this->access->resumeChannel($this->owner, $this->method, $this->code());
        $this->getSigned($this->checkPath($ref), $next)->assertOk();
        $this->getSigned($this->automaticPath($ref), $next)->assertUnprocessable();
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        DB::table('crypto_wallet_devices')->whereNull('revoked_at')->update(['sweep_mode' => 'automatic']);
        $this->expectException(ValidationException::class);
        $this->access->resumeChannel($this->owner, $this->method, $this->code());
    }

    public function test_shared_fee_account_cannot_issue_proofs_to_conflicting_devices_across_merchants(): void
    {
        $this->useMainnetMethod('ethereum-mainnet', 'USDT');
        $this->allowMainnetSweep('usdt_erc20');
        $other = Merchant::create(['name' => 'Other', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $this->credit($this->prepare($this->merchant), 'log:1');
        $this->credit($this->prepare($other), 'log:2');
        [$token, $ref] = $this->sweepSession();
        $originalKey = $this->key;
        $this->key = sodium_crypto_sign_keypair();
        $sibling = $this->pair($other);
        $siblingRef = $this->getSigned('/wallet/v1/addresses?binding='.$sibling['binding']['ref'], $sibling['token'])
            ->assertOk()->json('items.0.ref');
        $this->getSigned($this->checkPath($siblingRef), $sibling['token'])->assertUnprocessable();
        $this->key = $originalKey;
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $sameDevice = $this->pair($other);
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $this->getSigned($this->checkPath($siblingRef), $sameDevice['token'])->assertUnprocessable();
        $this->getSigned($this->checkPath($siblingRef), $token)->assertUnprocessable();
        $this->getSigned($this->checkPath($ref), $sameDevice['token'])->assertNotFound();

        SystemConfig::set('crypto.mainnet_platform_automatic_enabled', false);
        $this->getSigned($this->checkPath($ref), $token)->assertOk();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->getSigned($this->checkPath($siblingRef), $sameDevice['token'])->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$siblingRef, $sameDevice['token'])->assertOk();
    }

    public function test_merchant_mainnet_consent_cannot_be_resumed_or_transferred_to_another_operator(): void
    {
        $this->useMerchantOwner();
        $this->useMainnetMethod();
        $device = $this->pairChannel();
        $this->access->pauseChannel($this->owner, $this->method, $this->code());
        $this->useMerchantOwner();
        $this->assertFalse($this->access->canResumeChannel($this->owner, $this->method));
        try {
            $this->access->resumeChannel($this->owner, $this->method, $this->code());
            $this->fail('A second operator must not restore another operator’s signing device.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('mfa_code', $error->errors());
            $this->assertNotNull(DB::table('crypto_wallet_bindings')->sole()->sweep_paused_at);
        }
        DB::table('crypto_wallet_devices')->update(['actor_id' => $this->owner->id]);
        $this->getSigned('/wallet/v1/bindings?automatic=1', $device['token'])->assertForbidden();
        $this->getSigned('/wallet/v1/bindings', $device['token'])->assertUnauthorized();
    }

    public function test_two_merchant_operators_on_different_devices_cannot_share_mainnet_signing_access(): void
    {
        $operator = function (): User {
            $actor = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false, 'status' => true]);
            $actor->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
            $actor->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT,
                Permissions::CRYPTO_WALLET_PAIR, Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK);

            return $actor;
        };
        $this->owner = $operator();
        $this->useMainnetMethod('tron-mainnet', 'USDT');
        $this->allowMainnetSweep('usdt_trc20');
        $this->credit($this->prepare($this->merchant), 'log:0');
        [$token, $reference] = $this->sweepSession();
        $this->getSigned($this->automaticPath($reference), $token)->assertOk();
        $firstKey = $this->key;
        $this->key = sodium_crypto_sign_keypair();
        $this->owner = $operator();
        [$otherToken, $otherReference] = $this->sweepSession();
        $this->assertSame($reference, $otherReference);
        $this->getSigned($this->checkPath($reference), $otherToken)->assertUnprocessable();
        $this->key = $firstKey;
        $this->getSigned($this->automaticPath($reference), $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$reference, $token)->assertOk();
        $this->access->revokeActor($this->owner->id);
        $this->getSigned($this->automaticPath($reference), $token)->assertOk();
    }

    public function test_emergency_pause_stops_testnet_proofs_without_invalidating_read_access(): void
    {
        $this->useShastaMethod();
        $this->credit($this->prepare($this->merchant), 'log:1');
        [$token, $ref] = $this->sweepSession();
        SystemConfig::set('crypto.sweep_paused', true);
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
        SystemConfig::set('crypto.sweep_paused', false);
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
    }

    #[TestWith(['underpayment', '-1'])]
    #[TestWith(['expired_underpayment', '-1'])]
    #[TestWith(['overpayment', '1'])]
    #[TestWith(['late_or_mismatched_transfer', '0'])]
    #[TestWith(['order_not_payable', '0'])]
    public function test_both_sweep_modes_use_confirmed_discrepancies_without_settling_the_order(string $reason, string $delta): void
    {
        $this->useSepoliaMethod('ETH');
        $request = $this->prepare($this->merchant);
        $units = bcadd($request->due_units, $delta, 0);
        $event = $this->deposit($request, 'native:0', $units);
        if (in_array($reason, ['expired_underpayment', 'late_or_mismatched_transfer'], true)) {
            $this->travel(16)->minutes();
        }
        if ($reason === 'late_or_mismatched_transfer') {
            $event->update(['block_time' => now()]);
            CryptoWebhookReceipt::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
                'transaction_hash' => $event->transaction_hash, 'signature_mode' => 'address_history', 'status' => 'review', 'last_error_code' => 'manual_review_required']);
            $request->update(['status' => 'review', 'review_reason' => $reason]);
        }
        if ($reason === 'order_not_payable') {
            $request->order->update(['status' => 'expired']);
        }
        foreach (['verification_enabled', 'history_enabled', 'settlement_enabled'] as $setting) {
            SystemConfig::set('crypto.'.$setting, true);
        }
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame($reason, $request->refresh()->review_reason);
        $order = $request->order->fresh()->getAttributes();
        [$token, $ref] = $this->sweepSession();

        $manual = $this->getSigned($this->checkPath($ref), $token)->assertOk()
            ->assertJsonPath('item.status', 'confirmed')->assertJsonPath('item.credited', false)->assertJsonPath('item.review', false)
            ->assertJsonPath('item.evidence.0.units', $units)->assertJsonPath('proofs.0.tx_hash', $event->transaction_hash)->json();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk()->assertExactJson($manual);
        $this->assertSame($order, $request->order->fresh()->getAttributes());
        $this->assertSame($reason, $request->refresh()->review_reason);
        $this->assertNull($request->credited_at);
        $this->assertDatabaseCount('crypto_payment_resolutions', 0);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertDatabaseCount('crypto_asset_balances', 0);
        $this->assertDatabaseCount('merchant_balance_transactions', 0);
        Http::assertNothingSent();
    }

    #[TestWith(['999', false])]
    #[TestWith(['1000', false])]
    #[TestWith(['1001', false])]
    #[TestWith(['1000', true])]
    public function test_top_up_after_underpayment_refreshes_both_sweep_proofs_without_crediting_the_order(string $units, bool $late): void
    {
        $this->useSepoliaMethod('ETH');
        $request = $this->prepare($this->merchant);
        $first = $this->deposit($request, 'native:0', bcsub($request->due_units, '1000', 0));
        foreach (['verification_enabled', 'history_enabled', 'settlement_enabled'] as $setting) {
            SystemConfig::set('crypto.'.$setting, true);
        }
        $settlement = app(CryptoSettlementService::class);
        $this->assertSame('review', $settlement->settle($request->merchant_id, $request->id));
        $this->assertSame('underpayment', $request->refresh()->review_reason);
        $order = $request->order->getAttributes();
        [$token, $ref] = $this->sweepSession();
        $version = $this->getSigned($this->automaticPath($ref), $token)->assertOk()->assertJsonCount(1, 'proofs')->json('item.version');

        if ($late) {
            $this->travel(16)->minutes();
        }
        $second = $this->deposit($request, 'native:0', $units);
        $second->update(['confirmed_at' => null]);
        $receipt = CryptoWebhookReceipt::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'transaction_hash' => $second->transaction_hash, 'signature_mode' => 'address_history', 'status' => 'confirming', 'last_error_code' => null]);
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()
            ->assertJsonPath('item.status', 'sweep_pending')->assertJsonPath('item.review', true);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $receipt->update(['last_error_code' => 'canonical_block_changed']);
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()
            ->assertJsonPath('item.status', 'review')->assertJsonPath('item.review', true);
        $second->update(['confirmed_at' => now()]);
        if ($late) {
            $receipt->update(['status' => 'review', 'last_error_code' => 'manual_review_required']);
        } else {
            $receipt->update(['status' => 'verified', 'last_error_code' => null]);
        }
        $this->assertSame('review', $settlement->settle($request->merchant_id, $request->id));
        $manual = $this->getSigned($this->checkPath($ref), $token)->assertOk()
            ->assertJsonPath('item.status', 'confirmed')->assertJsonPath('item.credited', false)->assertJsonPath('item.review', false)
            ->assertJsonCount(2, 'item.evidence')->assertJsonPath('item.evidence.1.units', $units)
            ->assertJsonPath('proofs.0.tx_hash', $first->transaction_hash)->assertJsonPath('proofs.1.tx_hash', $second->transaction_hash)->json();
        $this->assertGreaterThan($version, $manual['item']['version']);
        $this->getSigned($this->automaticPath($ref), $token)->assertOk()->assertExactJson($manual);
        $this->assertSame($order, $request->order->fresh()->getAttributes());
        $this->assertNull($request->refresh()->credited_at);
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
        $this->assertDatabaseCount('crypto_asset_balances', 0);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_top_up_after_credit_requires_the_original_income_and_a_distinct_confirmed_deposit(bool $late): void
    {
        $this->useSepoliaMethod('ETH');
        $request = $this->prepare($this->merchant);
        [$first, $balance] = $this->credit($request, 'native:0');
        if ($late) {
            $this->travel(16)->minutes();
        }
        $second = $this->deposit($request, 'native:0', '1234');
        foreach (['verification_enabled', 'history_enabled', 'settlement_enabled'] as $setting) {
            SystemConfig::set('crypto.'.$setting, true);
        }
        $this->assertSame('review', app(CryptoSettlementService::class)->settle($request->merchant_id, $request->id));
        $this->assertSame($late ? 'late_or_mismatched_transfer' : 'additional_payment', $request->refresh()->review_reason);
        $order = $request->order->getAttributes();
        $before = $balance->refresh()->getAttributes();
        [$token, $ref] = $this->sweepSession();
        $manual = $this->getSigned($this->checkPath($ref), $token)->assertOk()
            ->assertJsonPath('item.status', 'confirmed')->assertJsonPath('item.credited', true)->assertJsonPath('item.review', false)
            ->assertJsonCount(2, 'item.evidence')->assertJsonPath('item.evidence.1.units', '1234')
            ->assertJsonPath('proofs.0.tx_hash', $first->transaction_hash)->assertJsonPath('proofs.1.tx_hash', $second->transaction_hash)->json();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk()->assertExactJson($manual);
        $this->assertSame($order, $request->order->fresh()->getAttributes());
        $this->assertSame($before, $balance->refresh()->getAttributes());
        $this->assertDatabaseCount('crypto_ledger_entries', 1);

        $second->update(['confirmed_at' => null]);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $second->update(['confirmed_at' => now()]);
        $originalConfirmation = $first->confirmed_at;
        $first->update(['confirmed_at' => $request->credited_at->addSecond()]);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $first->update(['confirmed_at' => $originalConfirmation]);
        DB::table('crypto_chain_events')->where('id', $first->id)->update(['amount_units' => bcsub($request->due_units, '1', 0)]);
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        DB::table('crypto_chain_events')->where('id', $first->id)->update(['amount_units' => $request->due_units]);
        $request->update(['review_reason' => 'credited_chain_reorg']);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
    }

    public function test_uncredited_sweep_requires_all_received_funds_to_be_confirmed_without_conflicts(): void
    {
        $this->useUtxoMethod('bitcoin-testnet', self::TESTNET_3);
        $request = $this->prepare($this->merchant);
        $sibling = $this->siblingQuote($request);
        $request->order->update(['status' => 'expired']);
        $request->update(['status' => 'expired']);
        $event = $this->deposit($request, 'vout:1', '100');
        [$token, $ref] = $this->sweepSession();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $this->assertSame('expired', $request->order->refresh()->status);
        $request->update(['status' => 'review', 'review_reason' => 'credited_chain_reorg']);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $request->update(['review_reason' => 'underpayment']);
        $partial = $this->deposit($request, 'vout:2', '200');
        foreach ([['confirmed_at' => null], ['verified_at' => null], ['orphaned_at' => now()], ['block_height' => 99],
            ['block_time' => $request->created_at->copy()->subSecond()]] as $invalid) {
            $partial->update(['block_height' => 100, 'block_time' => $event->block_time, 'confirmed_at' => now(), 'verified_at' => now(), 'orphaned_at' => null, ...$invalid]);
            $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
            $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        }
        $partial->update(['block_time' => $event->block_time]);
        $this->getSigned($this->automaticPath($ref), $token)->assertOk()->assertJsonCount(2, 'proofs');
        $this->deposit($sibling, 'vout:3', '10');
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->assertDatabaseCount('crypto_ledger_entries', 0);
    }

    public function test_late_sweep_rejects_unrelated_receipts_and_cancelled_orders(): void
    {
        $this->useSepoliaMethod('ETH');
        $request = $this->prepare($this->merchant);
        $request->order->update(['status' => 'crypto_review']);
        $request->update(['status' => 'review', 'review_reason' => 'late_or_mismatched_transfer']);
        $event = $this->deposit($request, 'native:0');
        [$token, $ref] = $this->sweepSession();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $event->update(['block_time' => $request->expires_at->addSecond()]);
        $other = CryptoWebhookReceipt::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'signature_mode' => 'address_history', 'status' => 'review', 'last_error_code' => 'manual_review_required']);
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $other->update(['status' => 'ignored', 'last_error_code' => null]);
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $request->order->update(['status' => 'cancelled']);
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
    }

    #[TestWith(['accept'])]
    #[TestWith(['adjust'])]
    public function test_automatic_check_accepts_only_the_unchanged_manually_approved_evidence(string $action): void
    {
        $this->useShastaMethod();
        $request = $this->prepare($this->merchant);
        [$event, $balance] = $this->credit($request, 'log:1');
        $event->update(['block_time' => $request->expires_at->addSecond()]);
        $evidence = app(CryptoPaymentEvidenceService::class)->capture($request->order);
        CryptoPaymentResolution::query()->create([
            ...$request->only('merchant_id', 'order_id', 'network', 'asset'), 'crypto_payment_request_id' => $request->id,
            'operator_id' => $this->owner->id, 'crypto_asset_balance_id' => $balance->id, 'request_key' => (string) Str::uuid(),
            'action' => $action, 'evidence_hash' => $evidence['hash'], 'evidence_snapshot' => $evidence['snapshot'],
            'fee_snapshot' => $request->quote_snapshot, 'reason' => 'Test resolution', 'gross_before_units' => '0',
            'gross_after_units' => $request->due_units, 'fee_before_units' => '0', 'fee_after_units' => $request->fee_units,
            'net_before_units' => '0', 'net_after_units' => $request->net_units, 'balance_before_units' => '0',
            'balance_after_units' => $request->net_units, 'reserved_units' => '0', 'debt_before_units' => '0', 'debt_after_units' => '0',
        ]);
        [$token, $ref] = $this->sweepSession();

        $this->getSigned($this->checkPath($ref), $token)->assertOk()->assertJsonPath('item.status', 'credited');
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $event->update(['confirmed_at' => null]);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();

        $event->update(['confirmed_at' => now()]);
        $request->update(['status' => 'review', 'review_reason' => 'resolved_evidence_changed']);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $second = $this->deposit($request, 'log:2', '1234');
        CryptoWebhookReceipt::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $request->id,
            'transaction_hash' => $second->transaction_hash, 'signature_mode' => 'address_history', 'status' => 'verified', 'last_error_code' => null]);
        $updated = $this->getSigned($this->automaticPath($ref), $token)->assertOk()
            ->assertJsonPath('item.status', 'confirmed')->assertJsonPath('item.credited', true)->assertJsonPath('item.review', false)
            ->assertJsonCount(2, 'proofs')->assertJsonPath('proofs.1.tx_hash', $second->transaction_hash)->json();
        $this->getSigned($this->checkPath($ref), $token)->assertOk()->assertExactJson($updated);
        $this->assertDatabaseCount('crypto_payment_resolutions', 1);
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $event->update(['block_time' => now()]);
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
    }

    public function test_sweep_check_uses_the_stricter_valid_policy_and_refuses_invalid_minimums(): void
    {
        $this->useUtxoMethod('bitcoin-testnet', self::TESTNET_3);
        $request = $this->prepare($this->merchant);
        $this->credit($request, 'vout:2');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $setting = 'crypto.utxo_min_confirmations.'.$request->network;
        SystemConfig::set($setting, '2');
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('minimum_confirmations', 6);
        SystemConfig::set($setting, '12');
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('minimum_confirmations', 12);
        foreach (['', '0', '1.5', '100001'] as $invalid) {
            SystemConfig::set($setting, $invalid);
            $this->getSigned($path, $token)->assertUnprocessable();
        }
        SystemConfig::set($setting, '12');
        $quote = $request->quote_snapshot;
        unset($quote['verification_policy']['minimum_confirmations']);
        DB::table('crypto_payment_requests')->where('id', $request->id)->update(['quote_snapshot' => json_encode($quote, JSON_THROW_ON_ERROR)]);
        $this->getSigned($path, $token)->assertUnprocessable();
    }

    public function test_sweep_check_pins_ordered_outputs_to_consistent_verified_blocks(): void
    {
        $this->useUtxoMethod();
        $request = $this->prepare($this->merchant);
        [$first] = $this->credit($request, 'vout:12', '1');
        $second = CryptoChainEvent::factory()->create([
            ...$first->only(['merchant_id', 'crypto_payment_request_id', 'network', 'asset', 'transaction_hash', 'block_height', 'block_hash']),
            'event_position' => 'vout:0', 'amount_units' => bcsub($request->due_units, '1'), 'verified_at' => now(), 'confirmed_at' => now(),
        ]);
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $version = $this->getSigned($path, $token)->assertOk()->assertJsonCount(2, 'proofs')
            ->assertJsonPath('proofs.0.position', 'vout:12')->assertJsonPath('proofs.1.position', 'vout:0')
            ->assertJsonPath('proofs.1.block_hash', $first->block_hash)->json('item.version');

        $replacement = hash('sha256', 'replacement block');
        $second->update(['block_hash' => $replacement, 'block_height' => 101]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $first->update(['block_hash' => $replacement, 'block_height' => 101]);
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('item.version', $version)
            ->assertJsonPath('proofs.0.height', 101)->assertJsonPath('proofs.1.block_hash', $replacement);
        foreach ([['block_height' => 99], ['block_height' => 0], ['block_hash' => 'invalid'], ['block_hash' => str_repeat('0', 64)],
            ['verified_at' => null], ['confirmed_at' => null], ['orphaned_at' => now()]] as $invalid) {
            DB::table('crypto_chain_events')->where('crypto_payment_request_id', $request->id)->update([
                'block_height' => 101, 'block_hash' => $replacement, 'confirmed_at' => now(), 'verified_at' => now(), ...$invalid,
            ]);
            $this->getSigned($path, $token)->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
        }
    }

    #[TestWith([true, Permissions::CRYPTO_WALLET_SWEEP_CHECK])]
    #[TestWith([false, Permissions::CRYPTO_WALLET_SWEEP_CHECK])]
    #[TestWith([true, Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK])]
    #[TestWith([false, Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK])]
    #[TestWith([true, Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK])]
    #[TestWith([false, Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK])]
    public function test_merchant_and_agent_devices_require_a_separate_current_permission_for_sweep_checks(bool $merchantOwned, string $required): void
    {
        $this->owner = User::factory()->create(['is_super_admin' => false, 'status' => true,
            'merchant_id' => $merchantOwned ? $this->merchant->id : null]);
        $this->owner->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT, Permissions::CRYPTO_WALLET_PAIR);
        if (! $merchantOwned) {
            $this->merchant->update(['owner_id' => $this->owner->id]);
        }
        if ($required === Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK) {
            $this->useShastaMethod();
        } elseif ($required === Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK) {
            $this->useSepoliaMethod('USDT');
        } else {
            $this->useUtxoMethod();
        }
        $this->credit($this->prepare($this->merchant), $required === Permissions::CRYPTO_WALLET_SWEEP_CHECK ? 'vout:0' : 'log:0');
        $channel = $required === Permissions::CRYPTO_WALLET_SWEEP_CHECK;
        if ($channel) {
            $this->assertFalse($this->access->canAuthorizeChannel($this->owner, $this->method));
            $reader = $this->pair($this->merchant);
            $token = $reader['token'];
            $ref = $this->getSigned('/wallet/v1/addresses?binding='.$reader['binding']['ref'], $token)->assertOk()->json('items.0.ref');
        } else {
            [$token, $ref] = $this->sweepSession();
        }
        $path = $this->checkPath($ref);

        $this->owner->givePermissionTo(...array_diff([
            Permissions::CRYPTO_WALLET_SWEEP_CHECK, Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK, Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK,
        ], [$required]));
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->owner->givePermissionTo($required);
        if ($channel) {
            $this->getSigned($path, $token)->assertUnprocessable();
            [$token, $ref] = $this->sweepSession();
            $path = $this->checkPath($ref);
        }
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('binding.owner',
            $merchantOwned ? 'merchant:'.$this->merchant->id : 'user:'.$this->owner->id);
        if ($required !== Permissions::CRYPTO_WALLET_SWEEP_CHECK) {
            $this->getSigned($this->automaticPath($ref), $token)->assertOk()->assertJsonPath('binding.owner',
                $merchantOwned ? 'merchant:'.$this->merchant->id : 'user:'.$this->owner->id);
        }
        $this->owner->revokePermissionTo($required);
        if ($channel) {
            $this->getSigned($path, $token)->assertForbidden();
            $this->owner->givePermissionTo($required);
            $this->getSigned($path, $token)->assertUnauthorized();

            return;
        }
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
    }

    public function test_sweep_check_excludes_foreign_sources_and_rejects_used_destinations_across_merchants(): void
    {
        $this->useUtxoMethod();
        $this->credit($this->prepare($this->merchant), 'vout:0');
        [$token, $ref] = $this->sweepSession();
        $other = Merchant::create(['name' => 'Other', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $foreign = $this->prepare($other);
        $otherSession = $this->pair($other);
        $path = $this->checkPath($ref);
        $order = $this->makeOrder('allocated', 'allocated', ['merchant_id' => $other->id, 'payment_type' => 'crypto',
            'payment_method_id' => $this->method->id]);
        $reserved = app(CryptoAddressAllocationService::class)->allocate($other->id, $order->id, $this->method->id, 'allocated-not-published');

        $this->getSigned($path, $otherSession['token'])->assertNotFound();
        $this->getSigned($this->checkPath($ref, $foreign->cryptoAddress->address_key), $token)
            ->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
        $this->getSigned($this->checkPath($ref, $reserved->address_key), $token)->assertUnprocessable();
        $this->getSigned($this->checkPath($ref, hash('sha256', 'bitcoin-mainnet:'.$this->method->config['recovery_address_0'])), $token)
            ->assertUnprocessable();
        $this->getSigned($path, $token)->assertOk();
        $this->method->assignedMerchants()->detach($this->merchant->id);
        $this->getSigned($path, $token)->assertUnprocessable();
        $history = $this->pair($this->merchant);
        $historicalRef = $this->getSigned('/wallet/v1/addresses?binding='.$history['binding']['ref'], $history['token'])
            ->assertOk()->json('items.0.ref');
        $this->getSigned('/wallet/v1/addresses/'.$historicalRef, $history['token'])->assertOk();
        $this->getSigned($this->checkPath($historicalRef), $history['token'])->assertUnprocessable();
        $this->method->assignedMerchants()->attach($this->merchant);
        $this->getSigned($path, $history['token'])->assertForbidden();
        $this->getSigned($path, $token)->assertUnprocessable();
        $binding = $this->getSigned('/wallet/v1/bindings', $token)->assertOk()->json('bindings.0.ref');
        $rows = $this->getSigned('/wallet/v1/addresses?binding='.$binding, $token)->assertOk()->json('items');
        $restored = collect($rows)->firstWhere('merchant_id', (string) $this->merchant->id);
        $this->getSigned($this->checkPath($restored['ref']), $token)->assertOk();
        $this->merchant->update(['status' => false]);
        $this->getSigned($this->checkPath($restored['ref']), $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses?binding='.$binding, $token)->assertOk()->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.merchant_id', (string) $other->id);
    }

    public function test_sweep_check_blocks_new_unreconciled_income_on_another_quote_of_the_same_order(): void
    {
        $this->useUtxoMethod();
        $request = $this->prepare($this->merchant);
        [$token, $ref] = $this->sweepSession();
        $sibling = $this->siblingQuote($request);
        $this->credit($request, 'vout:2');
        $this->getSigned($this->checkPath($ref), $token)->assertOk();
        CryptoChainEvent::factory()->create(['merchant_id' => $request->merchant_id, 'crypto_payment_request_id' => $sibling->id,
            'asset' => 'BTC', 'network' => $request->network, 'event_position' => 'vout:3', 'verified_at' => now(), 'confirmed_at' => now()]);

        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
    }

    public function test_sweep_check_returns_422_for_an_income_voucher_not_bound_to_this_merchant_balance(): void
    {
        $this->useUtxoMethod();
        $request = $this->prepare($this->merchant);
        $this->credit($request, 'vout:0');
        [$token, $ref] = $this->sweepSession();
        $foreign = CryptoAssetBalance::factory()->create(['merchant_id' => Merchant::create(['name' => 'Other'])->id,
            'network' => $request->network, 'asset' => $request->asset]);
        DB::table('crypto_ledger_entries')->where('order_id', $request->order_id)->update(['crypto_asset_balance_id' => $foreign->id]);

        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
    }

    public function test_sweep_check_enforces_the_existing_device_read_limit_and_requires_a_signed_request(): void
    {
        $this->useUtxoMethod();
        $this->credit($this->prepare($this->merchant), 'vout:0');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);

        $this->get(self::ORIGIN.$path)->assertUnauthorized();
        for ($attempt = 1; $attempt < 60; $attempt++) {
            $this->getSigned('/wallet/v1/bindings', $token)->assertOk();
        }
        $this->getSigned($path, $token)->assertTooManyRequests();
    }

    public function test_conflicting_bound_custodian_blocks_sweep_even_if_the_other_channel_is_deleted(): void
    {
        $this->useUtxoMethod('bitcoin-testnet', self::TESTNET_3);
        $this->credit($this->prepare($this->merchant), 'vout:2');
        [$token, $ref] = $this->sweepSession();
        $duplicate = $this->importUtxo('bitcoin-testnet', $this->merchant->id);
        $duplicate->delete();

        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
    }

    public function test_an_unbound_legacy_key_with_reencoded_metadata_or_an_old_allocation_blocks_sweep(): void
    {
        $this->useUtxoMethod('bitcoin-testnet', self::TESTNET_3);
        $this->credit($this->prepare($this->merchant), 'vout:1');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $legacy = $this->method->replicate(['method_code_uniq']);
        $legacy->method_code = 'legacy';
        $legacy->merchant_id = $this->merchant->id;
        $payload = CryptoPublicKey::payload($legacy->config['extended_public_key']);
        $payload[6] = chr(ord($payload[6]) ^ 1);
        $legacy->config = ['extended_public_key' => CryptoPublicKey::base58Check($payload)] + $legacy->config;
        $legacy->saveOrFail();
        $this->getSigned($path, $token)->assertUnprocessable();

        $order = $this->makeOrder('legacy01', 'legacy01', ['payment_type' => 'crypto', 'payment_method_id' => $legacy->id]);
        app(CryptoAddressAllocationService::class)->allocate($this->merchant->id, $order->id, $legacy->id, 'legacy-allocation');
        $legacy->update(['config' => []]);
        $legacy->delete();
        $this->getSigned($path, $token)->assertUnprocessable();
    }

    #[TestWith([self::TESTNET_3, self::TESTNET_4])]
    #[TestWith([self::TESTNET_4, self::TESTNET_3])]
    #[TestWith([self::TESTNET_4, self::TESTNET_4])]
    #[TestWith(['', self::TESTNET_3])]
    public function test_sweep_returns_422_for_missing_or_unpinned_current_and_historical_genesis(string $original, string $current): void
    {
        $this->useUtxoMethod('bitcoin-testnet', $original);
        $this->credit($this->prepare($this->merchant), 'vout:0');
        [$token, $ref] = $this->sweepSession();
        SystemConfig::set('crypto.genesis_hashes.bitcoin-testnet', $current);

        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
    }

    public function test_sweep_check_returns_422_for_a_manual_recheck_and_404_for_an_address_that_left_the_scope(): void
    {
        $this->useUtxoMethod();
        $request = $this->prepare($this->merchant);
        $this->credit($request, 'vout:1');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        CryptoAddressCheck::factory()->create(['merchant_id' => $this->merchant->id, 'order_id' => $request->order_id,
            'kind' => 'manual', 'status' => 'running']);
        $this->getSigned($path, $token)->assertUnprocessable();

        $other = Merchant::create(['name' => 'Foreign', 'status' => true]);
        DB::table('crypto_addresses')->where('id', $request->crypto_address_id)->update(['merchant_id' => $other->id]);
        $this->getSigned($path, $token)->assertNotFound();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertNotFound();
    }

    #[TestWith(['ETH', 'native:0'])]
    #[TestWith(['USDT', 'log:12'])]
    public function test_sepolia_sweep_rechecks_the_original_payment_and_the_stricter_confirmation_policy(string $asset, string $position): void
    {
        $this->useSepoliaMethod($asset);
        $request = $this->prepare($this->merchant);
        [$event, $balance] = $this->credit($request, $position);
        [$token, $ref] = $this->sweepSession();
        $expected = $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()->json();
        $path = $this->checkPath($ref);
        $setting = 'crypto.evm_min_confirmations.ethereum-sepolia';
        SystemConfig::set($setting, '4');
        $this->getSigned($path, $token)->assertOk()->assertExactJson($expected + [
            'token_contract' => self::SEPOLIA_CONTRACT,
            'minimum_confirmations' => 12,
            'proofs' => [['tx_hash' => $event->transaction_hash, 'position' => $position, 'height' => 100,
                'block_hash' => '0x'.hash('sha256', 'block 100')]],
        ])->assertJsonPath('item.evidence.0.units', $request->due_units)
            ->assertJsonPath('binding.contract_address', $asset === 'ETH' ? null : self::SEPOLIA_CONTRACT);
        SystemConfig::set($setting, '36');
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('minimum_confirmations', 36);

        foreach ([hash('sha256', 'missing 0x'), '0x'.str_repeat('0', 64)] as $invalidHash) {
            $event->update(['block_hash' => $invalidHash]);
            $this->getSigned($path, $token)->assertUnprocessable();
        }
        $event->update(['block_hash' => '0x'.hash('sha256', 'block 100')]);
        DB::table('crypto_payment_requests')->where('id', $request->id)->update(['decimals' => 8]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertSame('0', $balance->refresh()->balance_units);
        Http::assertNothingSent();
    }

    public function test_sepolia_eth_returns_the_current_token_or_null_and_rejects_invalid_registration(): void
    {
        $this->useSepoliaMethod('ETH');
        $this->credit($this->prepare($this->merchant), 'native:0');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);

        SystemConfig::set('crypto.test_tokens.ethereum-sepolia', '');
        $this->getSigned($path, $token)->assertOk()->assertJsonStructure(['token_contract'])->assertJsonPath('token_contract', null);
        foreach (['not-an-address', '0x'.str_repeat('0', 40), '0xdac17f958d2ee523a2206206994597c13d831ec7'] as $invalid) {
            SystemConfig::set('crypto.test_tokens.ethereum-sepolia', $invalid);
            $this->getSigned($path, $token)->assertUnprocessable();
        }
        SystemConfig::set('crypto.test_tokens.ethereum-sepolia', '0x'.str_repeat('a', 40));
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('token_contract', '0x'.str_repeat('a', 40));
    }

    #[TestWith(['ETH', 'native:1'])]
    #[TestWith(['ETH', 'log:0'])]
    #[TestWith(['USDT', 'native:0'])]
    #[TestWith(['USDT', 'vout:0'])]
    public function test_sepolia_sweep_returns_422_for_incompatible_transfer_positions(string $asset, string $position): void
    {
        $this->useSepoliaMethod($asset);
        $this->credit($this->prepare($this->merchant), $position);
        [$token, $ref] = $this->sweepSession();

        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
    }

    public function test_sepolia_sweep_returns_422_for_duplicate_log_positions_in_one_block(): void
    {
        $this->useSepoliaMethod('USDT');
        $request = $this->prepare($this->merchant);
        [$first] = $this->credit($request, 'log:2', '1');
        $second = CryptoChainEvent::factory()->create([
            ...$first->only(['merchant_id', 'crypto_payment_request_id', 'network', 'asset', 'block_height', 'block_hash']),
            'event_position' => 'log:2', 'amount_units' => bcsub($request->due_units, '1'), 'verified_at' => now(), 'confirmed_at' => now(),
        ]);
        [$token, $ref] = $this->sweepSession();
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $second->update(['block_height' => 101, 'block_hash' => '0x'.hash('sha256', 'block 101')]);
        $this->getSigned($this->checkPath($ref), $token)->assertOk()->assertJsonCount(2, 'proofs')->assertJsonPath('proofs.1.height', 101);
    }

    public function test_sepolia_sweep_guards_shared_merchant_scope_target_and_current_contract(): void
    {
        $this->useSepoliaMethod('USDT');
        $this->credit($this->prepare($this->merchant), 'log:0');
        [$token, $ref] = $this->sweepSession();
        $other = Merchant::create(['name' => 'Other', 'status' => true]);
        $this->method->assignedMerchants()->attach($other);
        $address = $this->prepare($other)->cryptoAddress->address;
        $this->getSigned($this->checkPath($ref), $this->pair($other)['token'])->assertNotFound();
        foreach ([$address, $this->method->config['recovery_address_1'], self::SEPOLIA_CONTRACT, '0x'.str_repeat('0', 40)] as $target) {
            $path = $this->checkPath($ref, hash('sha256', 'ethereum-sepolia:'.strtolower($target)));
            $this->getSigned($path, $token)->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
        }
        SystemConfig::set('crypto.test_tokens.ethereum-sepolia', '0x'.str_repeat('C', 40));
        $this->getSigned($this->checkPath($ref), $token)->assertOk()->assertJsonPath('token_contract', self::SEPOLIA_CONTRACT);
        SystemConfig::set('crypto.test_tokens.ethereum-sepolia', '');
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        SystemConfig::set('crypto.test_tokens.ethereum-sepolia', '0x'.str_repeat('a', 40));
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
    }

    public function test_sepolia_sweep_returns_422_for_pending_receipts_and_only_resumes_after_clearance(): void
    {
        $this->useSepoliaMethod('USDT');
        $request = $this->prepare($this->merchant);
        $this->credit($request, 'log:1');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $receipt = CryptoWebhookReceipt::factory()->create(['merchant_id' => $request->merchant_id,
            'crypto_payment_request_id' => $request->id, 'signature_mode' => 'address_history']);

        $this->getSigned($path, $token)->assertUnprocessable();
        $this->getSigned($this->automaticPath($ref), $token)->assertUnprocessable();
        $receipt->update(['status' => 'ignored', 'processed_at' => now(), 'last_checked_at' => now(), 'verification_attempts' => 1]);
        $this->getSigned($path, $token)->assertOk();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_automatic_check_returns_422_until_all_quotes_in_the_same_order_are_clear(): void
    {
        $this->useUtxoMethod('bitcoin-testnet', self::TESTNET_3);
        $request = $this->prepare($this->merchant);
        [$token, $ref] = $this->sweepSession();
        $path = $this->automaticPath($ref);
        $sibling = $this->siblingQuote($request);
        $this->credit($request, 'vout:0');
        $sibling->update(['history_query_state' => ['restart' => 'test'], 'status' => 'expired']);

        $this->getSigned($path, $token)->assertUnprocessable();
        $sibling->update(['history_query_state' => null, 'history_error_code' => 'history_failed']);
        $this->getSigned($path, $token)->assertUnprocessable();
        $sibling->update(['history_error_code' => null]);
        $this->getSigned($path, $token)->assertOk();
        $sibling->update(['credited_at' => now()]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
    }

    public function test_sepolia_sweep_returns_422_when_the_same_custodian_reuses_the_eth_key_for_erc20(): void
    {
        $this->useSepoliaMethod('ETH');
        $this->credit($this->prepare($this->merchant), 'native:0');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $this->getSigned($path, $token)->assertOk();

        $this->useSepoliaMethod('USDT', swapBranches: true);
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
    }

    public function test_tron_mainnet_rejects_a_shasta_chain_identity_even_with_sweep_permissions(): void
    {
        $this->useMainnetMethod('tron-mainnet', 'USDT');
        $this->allowMainnetSweep('usdt_trc20');
        $this->credit($this->prepare($this->merchant), 'log:2');
        [$token, $ref] = $this->sweepSession();
        SystemConfig::set('crypto.genesis_hashes.tron-mainnet', self::SHASTA_GENESIS);
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()->assertJsonPath('binding.network', 'tron-mainnet');
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
    }

    public function test_shasta_sweep_uses_receipt_local_log_positions_and_the_stricter_confirmation_policy(): void
    {
        $this->useShastaMethod();
        $request = $this->prepare($this->merchant);
        [$first, $balance] = $this->credit($request, 'log:0', '1');
        $second = CryptoChainEvent::factory()->create([
            ...$first->only(['merchant_id', 'crypto_payment_request_id', 'network', 'asset', 'block_height', 'block_hash']),
            'event_position' => 'log:0', 'amount_units' => bcsub($request->due_units, '1'), 'verified_at' => now(), 'confirmed_at' => now(),
        ]);
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $expected = $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk()->json();
        SystemConfig::set('crypto.tron_min_confirmations.tron-shasta', '1');
        SystemConfig::set('crypto.genesis_hashes.tron-shasta', strtoupper(self::SHASTA_GENESIS));
        $this->getSigned($path, $token)->assertOk()->assertExactJson($expected + [
            'genesis_hash' => self::SHASTA_GENESIS, 'token_contract' => self::SHASTA_CONTRACT,
            'minimum_confirmations' => 20,
            'proofs' => [
                ['tx_hash' => $first->transaction_hash, 'position' => 'log:0', 'height' => 100, 'block_hash' => $first->block_hash],
                ['tx_hash' => $second->transaction_hash, 'position' => 'log:0', 'height' => 100, 'block_hash' => $second->block_hash],
            ],
        ]);
        SystemConfig::set('crypto.tron_min_confirmations.tron-shasta', '35');
        $this->getSigned($path, $token)->assertOk()->assertJsonPath('minimum_confirmations', 35);
        $second->update(['block_height' => 101]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $second->update(['block_height' => 100, 'confirmed_at' => null]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->assertDatabaseCount('crypto_ledger_entries', 1);
        $this->assertSame('0', $balance->refresh()->balance_units);
        Http::assertNothingSent();
    }

    #[TestWith(['vout:0'])]
    #[TestWith(['native:0'])]
    #[TestWith(['log:10000'])]
    public function test_shasta_sweep_rejects_positions_outside_the_verified_trc20_log_range(string $position): void
    {
        $this->useShastaMethod();
        $this->credit($this->prepare($this->merchant), $position);
        [$token, $ref] = $this->sweepSession();
        $this->getSigned($this->checkPath($ref), $token)->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
    }

    public function test_shasta_sweep_requires_registered_contract_and_pinned_current_and_historical_genesis(): void
    {
        $this->useShastaMethod();
        $request = $this->prepare($this->merchant);
        [$event] = $this->credit($request, 'log:9999');
        [$token, $ref] = $this->sweepSession();
        $path = $this->checkPath($ref);
        $this->getSigned($path, $token)->assertOk();
        foreach (['', strtolower(self::SHASTA_CONTRACT), 'TNPeeaaFB7K9cmo4uQpcU32zGK8G1NYqeL'] as $invalid) {
            SystemConfig::set('crypto.test_tokens.tron-shasta', $invalid);
            $this->getSigned($path, $token)->assertUnprocessable();
        }
        SystemConfig::set('crypto.test_tokens.tron-shasta', self::SHASTA_CONTRACT);
        SystemConfig::set('crypto.genesis_hashes.tron-shasta', substr(self::SHASTA_GENESIS, -8));
        $this->getSigned($path, $token)->assertUnprocessable();
        SystemConfig::set('crypto.genesis_hashes.tron-shasta', self::SHASTA_GENESIS);
        $this->getSigned($path, $token)->assertOk();
        $event->update(['block_hash' => str_repeat('a', 64)]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $event->update(['block_hash' => sprintf('%016x', 100).str_repeat('d', 48)]);
        $quote = $request->quote_snapshot;
        $quote['verification_policy']['genesis_hash'] = self::TESTNET_3;
        DB::table('crypto_payment_requests')->where('id', $request->id)->update(['quote_snapshot' => json_encode($quote, JSON_THROW_ON_ERROR)]);
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
    }

    public function test_shasta_sweep_isolates_agent_merchant_scopes_even_from_other_administrators_and_legacy_wallets(): void
    {
        $super = $this->owner;
        $this->owner = User::factory()->create(['is_super_admin' => false, 'status' => true, 'merchant_id' => null]);
        $this->owner->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT,
            Permissions::CRYPTO_WALLET_PAIR, Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK);
        $this->merchant->update(['owner_id' => $this->owner->id]);
        $this->useShastaMethod();
        $this->assertFalse($this->access->canAccess($super, $this->method, Permissions::CRYPTO_WALLET_PAIR));
        $this->credit($this->prepare($this->merchant), 'log:2');
        [$token, $ref] = $this->sweepSession();
        $other = Merchant::create(['name' => 'Other', 'status' => true, 'owner_id' => $this->owner->id]);
        $this->method->assignedMerchants()->attach($other);
        $foreign = $this->prepare($other)->cryptoAddress->address;
        $path = $this->checkPath($ref);
        $otherToken = $this->pair($other)['token'];
        $this->getSigned($path, $otherToken)->assertNotFound();
        $this->getSigned($this->automaticPath($ref), $otherToken)->assertNotFound();
        $this->getSigned($this->automaticPath($ref), $token)->assertOk()->assertDontSee($foreign);
        $this->getSigned($this->automaticPath($ref, hash('sha256', 'tron-shasta:'.$foreign)), $token)->assertUnprocessable();
        $this->getSigned($path, $token)->assertOk()->assertDontSee($foreign);
        foreach ([$foreign, $this->method->config['recovery_address_0'], self::SHASTA_CONTRACT,
            'T9yD14Nj9j7xAB4dbGeiX9h8unkKHxuWwb', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'] as $target) {
            $this->getSigned($this->checkPath($ref, hash('sha256', 'tron-shasta:'.$target)), $token)
                ->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
        }
        $legacy = $this->method->replicate(['method_code_uniq']);
        $legacy->method_code = 'legacy';
        $legacy->merchant_id = $other->id;
        $legacy->saveOrFail();
        $legacy->delete();
        $this->getSigned($path, $token)->assertUnprocessable();
        $this->getSigned('/wallet/v1/addresses/'.$ref, $token)->assertOk();
    }

    #[TestWith(['bitcoin-testnet', 'BTC', 'vout:0'])]
    #[TestWith(['litecoin-testnet', 'LTC', 'vout:1'])]
    #[TestWith(['ethereum-sepolia', 'ETH', 'native:0'])]
    #[TestWith(['ethereum-sepolia', 'USDT', 'log:1'])]
    #[TestWith(['tron-shasta', 'USDT', 'log:1'])]
    public function test_sweeps_only_block_another_channels_recovery_addresses_when_derivation_proves_the_claim(
        string $network, string $asset, string $position,
    ): void {
        $this->useTestnetMethod($network, $asset);
        $this->credit($this->prepare($this->merchant), $position);
        [$token, $ref] = $this->sweepSession();
        $package = json_decode(file_get_contents(base_path('wallet/test/fixtures/testnet.json')), true, flags: JSON_THROW_ON_ERROR);
        $publicKey = $package['entries'][$asset === 'ETH' ? 3 : 2]['config']['extended_public_key'];
        $derivation = app(CryptoAddressDerivationService::class);
        $key = fn (string $address): string => app(CryptoAssetRegistry::class)->addressKey($network, $address);
        $reference = $this->method->config['recovery_address_0'];
        $first = $derivation->deriveAddress($network, $publicKey, 0, $reference);
        $second = $derivation->deriveAddress($network, $publicKey, 1, $reference);
        $other = $this->method->replicate(['method_code_uniq']);
        $other->method_code = 'other';
        $other->merchant_id = Merchant::create(['name' => 'Other', 'status' => true])->id;
        $other->config = ['extended_public_key' => $publicKey, 'recovery_address_0' => $first, 'recovery_address_1' => $second] + $other->config;
        $other->saveOrFail();
        $this->getSigned($this->checkPath($ref, $key($first)), $token)
            ->assertUnprocessable()->assertExactJson(['error' => 'wallet_request_denied']);
        $this->getSigned($this->automaticPath($ref, $key($first)), $token)->assertUnprocessable();
        $claimed = $derivation->deriveAddress($network, $publicKey, 9, $reference);
        $other->update(['config' => ['recovery_address_0' => $claimed] + $other->config]);
        $other->delete();
        $this->getSigned($this->checkPath($ref, $key($second)), $token)->assertUnprocessable();
        $this->getSigned($this->automaticPath($ref, $key($second)), $token)->assertUnprocessable();
        $this->getSigned($this->checkPath($ref, $key($claimed)), $token)->assertOk()->assertDontSee($first);
        $this->getSigned($this->automaticPath($ref, $key($claimed)), $token)->assertOk()->assertDontSee($second);
    }

    /** @return iterable<string,array{string,string,string,string}> */
    public static function walletInteropCases(): iterable
    {
        if (getenv('SSCPAY_WALLET_INTEROP') !== '1') {
            yield 'opt in' => ['', '', '', ''];

            return;
        }

        foreach (['super', 'agent', 'merchant'] as $role) {
            foreach ([
                ['bitcoin-testnet', 'BTC', 'vout:0'],
                ['litecoin-testnet', 'LTC', 'vout:1'],
                ['ethereum-sepolia', 'ETH', 'native:0'],
                ['ethereum-sepolia', 'USDT', 'log:1'],
                ['tron-shasta', 'USDT', 'log:0'],
                ['bitcoin-mainnet', 'BTC', 'vout:0'],
                ['litecoin-mainnet', 'LTC', 'vout:1'],
                ['ethereum-mainnet', 'ETH', 'native:0'],
                ['ethereum-mainnet', 'USDT', 'log:1'],
                ['tron-mainnet', 'USDT', 'log:0'],
            ] as [$network, $asset, $position]) {
                yield "$role $network $asset" => [$role, $network, $asset, $position];
            }
        }
    }

    #[Group('wallet-interop')]
    #[DataProvider('walletInteropCases')]
    public function test_compiled_wallet_obeys_the_current_custodian_and_merchant_scope(
        string $role, string $network, string $asset, string $position,
    ): void {
        config(['app.url' => 'https://pay.example.test', 'app.wallet_base_url' => self::ORIGIN]);
        $super = $this->owner;
        $permission = match ($network) {
            'ethereum-mainnet', 'ethereum-sepolia' => Permissions::CRYPTO_WALLET_EVM_SWEEP_CHECK,
            'tron-mainnet', 'tron-shasta' => Permissions::CRYPTO_WALLET_TRON_SWEEP_CHECK,
            default => Permissions::CRYPTO_WALLET_SWEEP_CHECK,
        };
        if ($role !== 'super') {
            $this->owner = User::factory()->create(['status' => true, 'is_super_admin' => false,
                'merchant_id' => $role === 'merchant' ? $this->merchant->id : null]);
            $this->owner->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
            $this->owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::CRYPTO_WALLET_IMPORT,
                Permissions::CRYPTO_WALLET_PAIR, $permission);
            if ($role === 'agent') {
                $this->merchant->update(['owner_id' => $this->owner->id]);
            }
        }
        if (str_ends_with($network, '-mainnet')) {
            $this->useMainnetMethod($network, $asset);
            $this->allowMainnetSweep(CryptoNetworkPolicy::MAINNET_ASSETS[$network.':'.$asset]);
        } else {
            $this->useTestnetMethod($network, $asset);
        }
        if ($role !== 'super') {
            $this->assertFalse($this->access->canAccess($super, $this->method, Permissions::CRYPTO_WALLET_PAIR));
            $this->assertTrue($this->access->canRevoke($super, $this->method));
        }
        $primary = $this->prepare($this->merchant);
        $this->credit($primary, $position);
        $other = null;
        if ($role !== 'merchant') {
            $other = Merchant::create(['name' => 'Sibling', 'status' => true, 'owner_id' => $this->owner->id]);
            $this->method->assignedMerchants()->attach($other);
            $this->credit($this->prepare($other, mockRelease: false), $position);
            if (str_ends_with($network, '-mainnet')) {
                $this->method->assignedMerchants()->detach($other->id);
            }
        }
        $ledger = fn (): string => DB::table('crypto_ledger_entries')->orderBy('id')->get()->toJson();
        $before = $ledger();
        $order = $primary->order->refresh()->getAttributes();

        $this->runWalletClient($other, $super, $permission);

        $this->assertDatabaseCount('crypto_wallet_sweeps', 1);
        $this->assertDatabaseHas('crypto_wallet_sweeps', [
            'merchant_id' => $primary->merchant_id, 'order_id' => $primary->order_id, 'crypto_address_id' => $primary->crypto_address_id,
            'transaction_hash' => hash('sha256', 'interop-sweep'), 'amount_units' => bcsub($primary->due_units, '1', 0),
        ]);
        $this->assertSame($order, $primary->order->refresh()->getAttributes());
        $this->assertSame($before, $ledger());
        Http::assertNothingSent();
    }

    #[Group('wallet-interop')]
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_compiled_wallet_pairs_and_syncs_five_mainnet_assets_after_one_confirmation(bool $channel): void
    {
        if (! $channel) {
            $this->useMerchantOwner();
        }
        $this->mockPlatformWalletRelease();
        $ids = [];
        foreach (['bitcoin-mainnet:BTC' => 'vout:0', 'litecoin-mainnet:LTC' => 'vout:1', 'ethereum-mainnet:ETH' => 'native:0',
            'ethereum-mainnet:USDT' => 'log:1', 'tron-mainnet:USDT' => 'log:0'] as $asset => $position) {
            $this->useMainnetMethod(...explode(':', $asset));
            $this->credit($this->prepare($this->merchant, mockRelease: false), $position);
            $ids[] = $this->method->id;
        }
        $additional = array_slice($ids, 0, 4);
        $batch = $channel
            ? $this->access->pairChannel($this->owner, $this->method, $this->code(), true, additionalMethodIds: $additional)
            : $this->access->pair($this->owner, $this->method, $this->merchant->id, $this->code(), $additional);

        $this->runWalletClient(null, $this->owner, Permissions::CRYPTO_WALLET_PAIR, $batch);

        $devices = CryptoWalletAccessService::activeDevices()->whereNotNull('paired_at')->get();
        $this->assertCount(5, $devices);
        $this->assertCount(1, $devices->pluck('public_key')->unique());
        $this->assertSame([$channel ? 'manual' : null], $devices->pluck('sweep_mode')->unique()->all());
        $this->assertDatabaseCount('crypto_wallet_sweeps', 0);
        Http::assertNothingSent();
    }

    /** Replace only HTTPS with a bounded local pipe. The compiled client creates and signs its own requests. */
    private function runWalletClient(?Merchant $other, User $super, string $permission, #[\SensitiveParameter] ?string $batch = null): void
    {
        $this->assertFileExists(base_path('wallet/dist/src/core/sync.js'), 'Run npm run build in wallet/ first.');
        $environment = str_ends_with($this->method->config['network'], '-mainnet') ? 'mainnet' : 'testnet';
        $channel = $other && $environment === 'mainnet';
        // Mainnet cases already have a verified release fixture.
        $pin = $environment === 'testnet' ? $this->publishDeviceUpdateFixtures(Storage::fake('wallet-interop-release')) : '';
        $process = proc_open(['node', 'test/laravel-interop.mjs', $environment, $pin], [
            ['pipe', 'r'], ['pipe', 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        ], $pipes, base_path('wallet'), ['PATH' => getenv('PATH') ?: '']);
        $this->assertTrue(is_resource($process));

        try {
            $requests = 0;
            $deadline = hrtime(true) + 30_000_000_000;
            stream_set_timeout($pipes[1], 8);
            while ($requests < 64 && hrtime(true) < $deadline && ($line = fgets($pipes[1], 4096)) !== false) {
                $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                $reply = [];
                switch ($message['op']) {
                    case 'issue':
                        if ($batch !== null) {
                            $reply = ['batch' => $batch];
                            break;
                        }
                        if ($environment === 'mainnet') {
                            $reply = [
                                'primary' => $this->access->pairChannel($this->owner, $this->method, $this->code(), true, allowAutomatic: true),
                                'owner' => $channel ? 'user:'.$this->owner->id : 'merchant:'.$this->merchant->id,
                                'channel' => $channel, 'sibling' => null,
                            ];
                            break;
                        }
                        $reply = [
                            'primary' => $this->access->pair($this->owner, $this->method, $this->merchant->id, $this->code()),
                            'sibling' => $other ? $this->access->pair($this->owner, $this->method, $other->id, $this->code()) : null,
                            'owner' => $other ? 'user:'.$this->owner->id : 'merchant:'.$this->merchant->id,
                        ];
                        break;
                    case 'http':
                        $requests++;
                        $reply = $this->walletClientResponse($message);
                        break;
                    case 'disable':
                        $this->owner->revokePermissionTo($permission);
                        break;
                    case 'restore':
                        $this->owner->givePermissionTo($permission);
                        break;
                    case 'pauseChannel':
                        $this->assertSame('mainnet', $environment);
                        $this->assertSame(0, $this->access->pauseChannel($this->owner, $this->method, $this->code()));
                        $this->assertTrue($this->access->canResumeChannel($this->owner, $this->method));
                        break;
                    case 'resumeChannel':
                        $this->assertSame('mainnet', $environment);
                        $this->access->resumeChannel($this->owner, $this->method, $this->code());
                        $this->assertFalse($this->access->canResumeChannel($this->owner, $this->method));
                        break;
                    case 'emergency':
                        $this->travel(31)->seconds();
                        $code = app(AppAuthentication::class)->getCurrentCode($super, $super->getAppAuthenticationSecret());
                        $this->assertSame([], $this->access->revocationTargets($super, $this->method));
                        $this->assertSame(1, $this->access->revoke($super, $this->method, $code));
                        break;
                    case 'attach':
                        $this->assertTrue($channel);
                        $this->method->assignedMerchants()->attach($other);
                        break;
                    case 'detach':
                        $this->method->assignedMerchants()->detach($this->merchant->id);
                        if (! $channel) {
                            $reply['primary'] = $this->access->pair($this->owner, $this->method, $this->merchant->id, $this->code());
                        }
                        break;
                    case 'revoke':
                        $this->assertNotNull($other);
                        if ($channel) {
                            $this->travel(31)->seconds();
                            $code = app(AppAuthentication::class)->getCurrentCode($super, $super->getAppAuthenticationSecret());
                            $this->assertSame(1, $this->access->revokeChannel($super, $this->method, $code));
                            break;
                        }
                        $this->assertSame(1, $this->access->revoke($this->owner, $this->method, $this->code(), $other->id));
                        break;
                    case 'finished':
                        $this->assertSame($requests, $message['total']);
                        $this->assertGreaterThan(10, $requests);

                        return;
                    default:
                        $this->fail('Wallet client failed after '.$requests.' requests, HTTP '.(int) ($message['status'] ?? 0));
                }
                $json = json_encode($reply + ['time' => now()->timestamp], JSON_THROW_ON_ERROR)."\n";
                $this->assertSame(strlen($json), fwrite($pipes[0], $json));
            }
            $this->fail('Wallet client stopped or timed out after '.$requests.' requests.');
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }

    /**
     * @param  array{method:string,origin:string,path:string,headers:array<string,string>,body:string}  $request
     * @return array{status:int,json:string}|array{status:int,bytes:string,headers:array<string,?string>}
     */
    private function walletClientResponse(array $request): array
    {
        $this->assertSame(self::ORIGIN, $request['origin']);
        $this->assertStringStartsWith('/wallet/v1/', $request['path']);
        $headers = $request['headers'];
        $response = $this->call($request['method'], self::ORIGIN.$request['path'], [], [], [], [
            'HTTP_ACCEPT' => $headers['Accept'], 'CONTENT_TYPE' => $headers['Content-Type'] ?? 'application/json',
            'HTTP_AUTHORIZATION' => $headers['Authorization'] ?? null,
            'HTTP_X_WALLET_TIME' => $headers['X-Wallet-Time'], 'HTTP_X_WALLET_NONCE' => $headers['X-Wallet-Nonce'],
            'HTTP_X_WALLET_SIGNATURE' => $headers['X-Wallet-Signature'],
        ], $request['body']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        if (str_ends_with($request['path'], '/archive') && $response->isOk()) {
            $this->assertLessThan(128, $response->getFile()->getSize());

            return [
                'status' => 200, 'bytes' => base64_encode(file_get_contents($response->getFile()->getPathname())),
                'headers' => [
                    'content-length' => $response->headers->get('Content-Length'),
                    'content-type' => $response->headers->get('Content-Type'),
                ],
            ];
        }
        $inspect = $response->getContent();
        if ($request['path'] === '/wallet/v1/updates/linux-x64' && $response->isOk()) {
            // A random Base64 signature can contain a key prefix. Verify the signature and inspect the decoded manifest.
            $metadata = $response->json();
            $manifest = base64_decode($metadata['manifest'], true);
            $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($metadata['signature'], true),
                $manifest, base64_decode(config('wallet-release.public_key'), true)));
            unset($metadata['signature']);
            $metadata['manifest'] = $manifest;
            $inspect = json_encode($metadata, JSON_THROW_ON_ERROR);
        }
        $this->assertFalse((bool) preg_match('/tpub|xpub|tprv|xprv|extended_public_key|customer|passphrase|mnemonic/i', $inspect));

        return ['status' => $response->getStatusCode(), 'json' => $response->getContent()];
    }

    private function useMerchantOwner(): void
    {
        $this->owner = User::factory()->create(['merchant_id' => $this->merchant->id, 'is_super_admin' => false, 'status' => true]);
        $this->owner->saveAppAuthenticationSecret(app(AppAuthentication::class)->generateSecret());
        $this->owner->givePermissionTo(Permissions::PAYMENT_METHODS_MANAGE, Permissions::wallet());
    }

    private function useMainnetMethod(string $network = 'ethereum-mainnet', string $asset = 'ETH'): void
    {
        $slug = CryptoNetworkPolicy::MAINNET_ASSETS[$network.':'.$asset];
        SystemConfig::set('crypto.mainnet_checkout_enabled', true);
        SystemConfig::set('crypto.mainnet_checkout.'.$slug, true);
        $family = explode('-', $network)[0];
        $policy = match ($family) {
            'ethereum' => 'evm',
            'tron' => 'tron',
            default => 'utxo',
        };
        SystemConfig::set('crypto.'.$policy.'_min_confirmations.'.$network, (string) CryptoNetworkPolicy::MINIMUM[$network]);
        if (isset(CryptoNetworkPolicy::GENESIS[$network])) {
            SystemConfig::set('crypto.genesis_hashes.'.$network, CryptoNetworkPolicy::GENESIS[$network]);
        }
        $package = json_decode(file_get_contents(base_path('wallet/test/fixtures/mainnet.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->importWalletMethod($package, 'crypto_'.$family.'_'.strtolower($asset));
    }

    private function allowMainnetSweep(string $slug, bool $automatic = true): void
    {
        SystemConfig::set('crypto.mainnet_platform_automatic_enabled', $automatic);
        SystemConfig::set('crypto.mainnet_sweep_enabled', true);
        SystemConfig::set('crypto.mainnet_sweep.'.$slug, true);
    }

    private function useTestnetMethod(string $network, string $asset): void
    {
        match ($network) {
            'ethereum-sepolia' => $this->useSepoliaMethod($asset),
            'tron-shasta' => $this->useShastaMethod(),
            'bitcoin-testnet' => $this->useUtxoMethod($network, self::TESTNET_3),
            'litecoin-testnet' => $this->useUtxoMethod($network, '4966625a4b2851d9fdee139e56211a0d88575f59ed816ff5e6a63deb4e3e29a0'),
        };
    }

    private function useSepoliaMethod(string $asset, bool $swapBranches = false): void
    {
        SystemConfig::set('crypto.evm_min_confirmations.ethereum-sepolia', '12');
        SystemConfig::set('crypto.test_tokens.ethereum-sepolia', self::SEPOLIA_CONTRACT);
        $package = json_decode(file_get_contents(base_path('wallet/test/fixtures/testnet.json')), true, flags: JSON_THROW_ON_ERROR);
        $package['entries'] = array_values(array_filter($package['entries'], fn (array $entry): bool => $entry['config']['network'] !== 'tron-shasta'));
        if ($swapBranches) {
            $eth = &$package['entries'][2];
            $token = &$package['entries'][3];
            [$eth['source_fingerprint'], $token['source_fingerprint']] = [$token['source_fingerprint'], $eth['source_fingerprint']];
            foreach (['extended_public_key', 'recovery_address_0', 'recovery_address_1'] as $field) {
                [$eth['config'][$field], $token['config'][$field]] = [$token['config'][$field], $eth['config'][$field]];
            }
        }
        $this->importWalletMethod($package, 'crypto_ethereum_'.strtolower($asset));
    }

    private function useShastaMethod(): void
    {
        SystemConfig::set('crypto.tron_min_confirmations.tron-shasta', '20');
        SystemConfig::set('crypto.genesis_hashes.tron-shasta', self::SHASTA_GENESIS);
        SystemConfig::set('crypto.test_tokens.tron-shasta', self::SHASTA_CONTRACT);
        $package = json_decode(file_get_contents(base_path('wallet/test/fixtures/testnet.json')), true, flags: JSON_THROW_ON_ERROR);
        $package['entries'] = array_values(array_filter($package['entries'], fn (array $entry): bool => $entry['template_tag'] !== 'crypto_ethereum_usdt'));
        $this->importWalletMethod($package, 'crypto_tron_usdt');
    }

    /** @param  array<string,mixed>  $package */
    private function importWalletMethod(array $package, string $tag): void
    {
        $imports = app(CryptoWalletImportService::class);
        $preview = $imports->preview($this->owner, json_encode($package, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $result = $imports->import($this->owner, $preview, [
            'merchant_id' => $this->owner->merchant_id ?? 'system', 'prefix' => 'Wallet',
            'selected' => [$tag], 'mfa_code' => $this->code(),
        ]);
        $this->method = PaymentMethod::query()->findOrFail($result[0]['payment_method_id']);
        $this->method->update(['is_active' => true]);
        if ($this->method->isSystemLevel()) {
            $this->method->assignedMerchants()->attach($this->merchant);
        }
    }

    private function siblingQuote(CryptoPaymentRequest $request): CryptoPaymentRequest
    {
        $owner = $request->only('merchant_id', 'payment_method_id', 'order_id', 'network');
        $allocation = app(CryptoAddressAllocationService::class)->allocate($request->merchant_id, $request->order_id,
            $request->payment_method_id, 'late-quote-allocation');
        $address = CryptoAddress::factory()->create([...$owner, 'address' => $allocation->address,
            'derivation_index' => $allocation->derivation_index, 'crypto_address_allocation_id' => $allocation->id,
            'source_fingerprint' => $allocation->publicAccount->fingerprint]);

        return CryptoPaymentRequest::factory()->create([...$owner, 'asset' => 'BTC', 'decimals' => 8,
            'crypto_address_id' => $address->id, 'replaces_request_id' => $request->id, 'quote_snapshot' => $request->quote_snapshot]);
    }

    private function checkPath(string $reference, ?string $key = null): string
    {
        return '/wallet/v1/sweep-check/'.$reference.'?destination_key='.($key ?? hash('sha256', 'external-cold-wallet'));
    }

    private function automaticPath(string $reference, ?string $key = null): string
    {
        return '/wallet/v1/sweep-check/'.$reference.'?automatic=1&destination_key='.($key ?? hash('sha256', 'external-cold-wallet'));
    }

    /** @return array{string,string} */
    private function sweepSession(): array
    {
        $session = str_ends_with($this->method->config['network'], '-mainnet')
            ? $this->pairChannel()
            : $this->pair($this->merchant);
        $reference = $this->getSigned('/wallet/v1/addresses?binding='.$session['binding']['ref'], $session['token'])
            ->assertOk()->json('items.0.ref');

        return [$session['token'], $reference];
    }

    private function useUtxoMethod(string $network = 'bitcoin-mainnet', string $genesis = self::BTC_GENESIS): void
    {
        if (str_ends_with($network, '-mainnet')) {
            $asset = $network === 'bitcoin-mainnet' ? 'BTC' : 'LTC';
            $this->useMainnetMethod($network, $asset);
            $this->allowMainnetSweep(strtolower($asset), automatic: false);
            SystemConfig::set('crypto.genesis_hashes.'.$network, $genesis);

            return;
        }
        SystemConfig::set('crypto.genesis_hashes.'.$network, $genesis);
        SystemConfig::set('crypto.utxo_min_confirmations.'.$network, '6');
        $this->method = $this->importUtxo($network, $this->owner->merchant_id ?? 'system');
        $this->method->update(['is_active' => true]);
        if ($this->method->isSystemLevel()) {
            $this->method->assignedMerchants()->attach($this->merchant);
        }
    }

    private function importUtxo(string $network, int|string $target): PaymentMethod
    {
        [$family, $environment] = explode('-', $network);
        $tag = $family === 'bitcoin' ? 'crypto_bitcoin_btc' : 'crypto_litecoin_ltc';
        $package = json_decode(file_get_contents(base_path('wallet/test/fixtures/'.$environment.'.json')), true);
        if ($environment === 'testnet') {
            $package['entries'] = array_values(array_filter($package['entries'], fn (array $entry): bool => $entry['config']['asset'] !== 'USDT'));
        }
        $imports = app(CryptoWalletImportService::class);
        $preview = $imports->preview($this->owner, json_encode($package, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $result = $imports->import($this->owner, $preview, [
            'merchant_id' => $target, 'prefix' => 'UTXO', 'selected' => [$tag], 'mfa_code' => $this->code(),
        ]);

        return PaymentMethod::query()->findOrFail($result[0]['payment_method_id']);
    }

    private function code(): string
    {
        $this->travel(31)->seconds();

        return app(AppAuthentication::class)->getCurrentCode($this->owner, $this->owner->getAppAuthenticationSecret());
    }

    private function prepare(Merchant $merchant, bool $mockRelease = true): CryptoPaymentRequest
    {
        if ($mockRelease && str_ends_with($this->method->config['network'], '-mainnet')) {
            $this->mockPlatformWalletRelease();
        }
        $number = bin2hex(random_bytes(12));
        $order = $this->makeOrder($number, $number, ['merchant_id' => $merchant->id, 'payment_type' => 'crypto', 'payment_method_id' => $this->method->id]);
        $allocation = app(CryptoAddressAllocationService::class)->allocate($merchant->id, $order->id, $this->method->id, $number);

        return app(CryptoPaymentRequestService::class)->prepare($merchant->id, $order->id, $this->method->id,
            $allocation->address, $allocation->publicAccount->fingerprint, $allocation->derivation_index, 100, '2500', CarbonImmutable::now(), $allocation->id);
    }

    /** @return array<string,mixed> */
    private function issue(Merchant $merchant): array
    {
        return json_decode($this->access->pair($this->owner, $this->method, $merchant->id, $this->code()), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed> */
    private function pair(Merchant $merchant): array
    {
        return $this->exchange($this->issue($merchant)['code'])->assertOk()->json();
    }

    /** @return array<string,mixed> */
    private function pairChannel(bool $allowAutomatic = true): array
    {
        $package = json_decode($this->access->pairChannel($this->owner, $this->method, $this->code(), true, $allowAutomatic), true, flags: JSON_THROW_ON_ERROR);

        return $this->exchange($package['code'])->assertOk()
            ->assertJsonPath('binding.merchant_id', $this->method->isSystemLevel() ? 'channel' : (string) $this->merchant->id)
            ->assertJsonPath('expires_at', null)->json();
    }

    /** @param array<string,mixed> $extra */
    private function exchange(string $code, array $extra = []): TestResponse
    {
        return $this->getSigned('/wallet/v1/pair', '', body: json_encode([
            'code' => $code, 'public_key' => base64_encode(sodium_crypto_sign_publickey($this->key)),
        ] + $extra, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function getSigned(string $uri, string $token, ?string $nonce = null, ?int $time = null, ?string $signAs = null,
        string $origin = self::ORIGIN, string $body = ''): TestResponse
    {
        $method = $body === '' ? 'GET' : 'POST';
        $nonce ??= bin2hex(random_bytes(16));
        $time ??= now()->timestamp;
        $data = implode("\n", [$method, $origin, $signAs ?? $uri, $time, $nonce, hash('sha256', $body), hash('sha256', $token)]);
        $signature = sodium_crypto_sign_detached($data, sodium_crypto_sign_secretkey($this->key));

        return $this->call($method, $origin.$uri, [], [], [], [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => $token ? 'Bearer '.$token : null,
            'HTTP_X_WALLET_TIME' => (string) $time, 'HTTP_X_WALLET_NONCE' => $nonce,
            'HTTP_X_WALLET_SIGNATURE' => base64_encode($signature),
        ], $body);
    }
}
