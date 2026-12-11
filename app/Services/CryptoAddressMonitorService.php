<?php

namespace App\Services;

use App\Models\CryptoAddress;
use App\Models\CryptoAddressMonitor;
use App\Models\CryptoCheckout;
use App\Models\CryptoPaymentRequest;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\SystemConfig;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoRuntimeSettings;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CryptoAddressMonitorService
{
    public function __construct(private readonly TatumSubscriptionClient $tatum, private readonly CryptoAddressCheckService $checks) {}

    public function prepare(int $merchantId, int $requestId, bool $historyOnly = false): CryptoAddressMonitor
    {
        $this->assertEnabled();
        $request = CryptoPaymentRequest::query()->forMerchant($merchantId)->findOrFail($requestId);

        return DB::transaction(function () use ($merchantId, $request, $historyOnly): CryptoAddressMonitor {
            CryptoRuntimeSettings::lockCredentials(str_ends_with($request->network, '-mainnet') ? 'mainnet' : 'testnet');
            Merchant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($merchantId);
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($request->order_id);
            $fresh = CryptoPaymentRequest::query()->forMerchant($merchantId)->where('order_id', $order->id)->lockForUpdate()->findOrFail($request->id);
            $address = CryptoAddress::query()->forMerchant($merchantId)->where('order_id', $order->id)
                ->where('payment_method_id', $fresh->payment_method_id)->findOrFail($fresh->crypto_address_id);
            if ($address->network !== $fresh->network) {
                throw new DomainException('Payment request and permanent address binding do not match.');
            }
            $generation = 1;
            if ($fresh->current_monitor_id !== null) {
                $existing = CryptoAddressMonitor::query()->forMerchant($merchantId)->where('crypto_payment_request_id', $fresh->id)
                    ->lockForUpdate()->findOrFail($fresh->current_monitor_id);
                if ($existing->status !== 'cold') {
                    return $existing;
                }
                $maxRenewals = SystemConfig::get('crypto.subscription_reopen_max_renewals', '0');
                if (! is_string($maxRenewals) || ! preg_match('/^[0-9]{1,6}$/D', $maxRenewals)
                    || $existing->generation > (int) $maxRenewals || ! $existing->backfill_completed_at
                    || ! $existing->cancelled_at || $existing->backfill_completed_at->lt($existing->cancelled_at)) {
                    throw new DomainException('Restoring this subscription requires completed gap backfill and an allowed renewal.');
                }
                $generation = $existing->generation + 1;
            }
            if ($order->payment_type !== 'crypto' || $order->status !== 'pending' || $order->paid_at !== null
                || ! in_array($fresh->status, $historyOnly ? ['preparing', 'ready', 'expired'] : ['preparing', 'ready'], true)
                || (! $historyOnly && ! $fresh->expires_at->isFuture())) {
                throw new DomainException('Payment request is not eligible for subscription preparation.');
            }
            $environment = str_ends_with($fresh->network, '-mainnet') ? 'mainnet' : 'testnet';
            $this->tatum->assertCredentialsConfigured($environment);
            $ttl = $this->ttl($fresh);
            $uuid = (string) Str::uuid();
            $base = CryptoRuntimeSettings::get('webhook_base_url');
            $parts = is_string($base) ? parse_url($base) : false;
            if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
                || ! in_array($parts['path'] ?? '', ['', '/'], true) || strlen($base) > 300) {
                throw new DomainException('A dedicated HTTPS webhook origin must be configured.');
            }
            $monitor = CryptoAddressMonitor::query()->create([
                'merchant_id' => $merchantId, 'crypto_payment_request_id' => $fresh->id, 'crypto_address_id' => $fresh->crypto_address_id,
                'generation' => $generation, 'callback_uuid' => $uuid,
                'callback_url' => rtrim($base, '/').route('webhooks.tatum', ['environment' => $environment, 'monitor' => $uuid], false),
                'network' => $fresh->network, 'environment' => $environment,
                'credential_fingerprint' => $this->tatum->credentialFingerprint($environment),
                'status' => 'preparing', 'first_create_pending' => true, 'ttl_seconds' => $ttl, 'next_attempt_at' => now(),
            ]);
            $fresh->update(['current_monitor_id' => $monitor->id]);

            return $monitor;
        }, 3);
    }

    public function synchronize(int $merchantId, int $monitorId): bool
    {
        $this->assertEnabled();

        return Cache::lock('crypto-subscription:'.$monitorId, 120)->block(5, function () use ($merchantId, $monitorId): bool {
            $monitors = CryptoAddressMonitor::query()->forMerchant($merchantId);
            $monitor = (clone $monitors)->forIndependentMaintenance()->find($monitorId);
            if ($monitor === null) {
                $monitors->findOrFail($monitorId, ['id']);

                return true;
            }

            return $this->synchronizeMonitor($monitor);
        });
    }

    /** Activation and verification share the monitor lock. Existing subscriptions keep their original expiry. */
    public function checkActive(int $merchantId, int $monitorId, bool $synchronize = false, ?string &$failureCode = null): bool
    {
        $this->assertEnabled();
        $failureCode = null;

        return Cache::lock('crypto-subscription:'.$monitorId, 120)->block(5, function () use ($merchantId, $monitorId, $synchronize, &$failureCode): bool {
            $monitor = CryptoAddressMonitor::query()->forMerchant($merchantId)->findOrFail($monitorId);
            $attempts = $monitor->attempts;
            $active = $this->checkMonitor($monitor, $synchronize);
            if (! $active && $monitor->attempts > $attempts) {
                $failureCode = $monitor->last_error_code;
            }

            return $active;
        });
    }

    private function checkMonitor(CryptoAddressMonitor $monitor, bool $synchronize): bool
    {
        if ($synchronize && ($monitor->status !== 'active' || $monitor->expires_at?->isPast())) {
            return $this->synchronizeMonitor($monitor)
                && $monitor->status === 'active' && $monitor->expires_at?->isFuture();
        }
        if ($monitor->status !== 'active' || ! $monitor->expires_at?->isFuture() || $monitor->subscription_id === null
            || $monitor->next_attempt_at?->isFuture()) {
            return false;
        }
        if ($monitor->credential_fingerprint !== $this->tatum->credentialFingerprint($monitor->environment)) {
            $this->failure($monitor, 'credential_changed');

            return false;
        }
        try {
            $remote = $this->tatum->get($monitor->environment, $monitor->subscription_id);
        } catch (DomainException $exception) {
            $this->failure($monitor, 'provider_failure');
            throw $exception;
        }
        if ($remote === null) {
            $this->recordCancellation($monitor);
            $monitor->update(['backfill_completed_at' => null,
                'last_error_code' => 'remote_subscription_missing']);

            return false;
        }

        if (($remote['id'] ?? null) !== $monitor->subscription_id || ! $this->tatum->matches($monitor, $remote)) {
            $this->failure($monitor, 'remote_identity_mismatch');

            return false;
        }
        if ($monitor->next_attempt_at !== null) {
            $monitor->update(['last_error_code' => null, 'next_attempt_at' => null]);
        }

        return true;
    }

    private function synchronizeMonitor(CryptoAddressMonitor $monitor): bool
    {
        if ($monitor->status === 'cold') {
            return true;
        }
        if ($monitor->next_attempt_at?->isFuture()) {
            return false;
        }
        try {
            if ($monitor->credential_fingerprint !== $this->tatum->credentialFingerprint($monitor->environment)) {
                $this->failure($monitor, 'credential_changed');

                return false;
            }
            if ($monitor->status === 'cancelling' || ($monitor->status === 'active' && $monitor->expires_at?->isPast())) {
                return $this->cancelExpired($monitor);
            }
            if ($monitor->status === 'active') {
                return true;
            }
            $request = CryptoPaymentRequest::query()->forMerchant($monitor->merchant_id)->findOrFail($monitor->crypto_payment_request_id);
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $monitor->merchant_id)->findOrFail($request->order_id);
            $payable = $request->expires_at->isFuture() && $request->credited_at === null && CryptoCheckoutGuard::canCreditOrder($order);
            $mayCreate = $payable && (! in_array($request->status, ['preparing', 'confirming'], true) || ! CryptoCheckout::query()
                ->forMerchant($monitor->merchant_id)->where('order_id', $order->id)
                ->where('current_request_id', $request->id)->where('status', 'failed')->exists());
            $id = $monitor->subscription_id;
            if ($mayCreate) {
                $this->tatum->enableHmac($monitor->environment);
            }
            $firstCreate = $mayCreate && $monitor->first_create_pending && $monitor->status === 'preparing';
            $monitor->update(['status' => 'creating', 'first_create_pending' => false]);
            if ($id === null) {
                $matches = $firstCreate ? [] : $this->tatum->matchingIds($monitor);
                if (count($matches) > 1) {
                    $this->failure($monitor, 'subscription_conflict');

                    return false;
                }
                $id = $matches[0] ?? null;
                if ($id === null) {
                    if (! $mayCreate) {
                        $this->recordCancellation($monitor);

                        return true;
                    }
                    try {
                        $id = $this->tatum->create($monitor);
                    } catch (DomainException) {
                        $matches = $this->tatum->matchingIds($monitor);
                        if (count($matches) !== 1) {
                            $this->failure($monitor, 'create_result_uncertain');

                            return false;
                        }
                        $id = $matches[0];
                    }
                }
                $monitor->update(['subscription_id' => $id]);
            }
            if (! $payable) {
                return $this->cancelExpired($monitor);
            }
            $remote = $this->tatum->get($monitor->environment, $id);
            if ($remote === null && ! $mayCreate) {
                $this->recordCancellation($monitor);

                return true;
            }
            if ($remote === null || ! $this->tatum->matches($monitor, $remote) || ($remote['id'] ?? null) !== $id) {
                $this->failure($monitor, 'remote_identity_mismatch');

                return false;
            }
            if (! $mayCreate) {
                $this->tatum->enableHmac($monitor->environment);
            }
            $expires = now()->addSeconds($monitor->ttl_seconds);
            if ($expires->lt($request->expires_at)) {
                $expires = $request->expires_at;
            }
            $monitor->update(['status' => 'active', 'activated_at' => now(), 'expires_at' => $expires,
                'last_error_code' => null, 'next_attempt_at' => null]);

            return true;
        } catch (DomainException) {
            $this->failure($monitor, 'provider_failure');

            return false;
        }
    }

    private function cancelExpired(CryptoAddressMonitor $monitor): bool
    {
        if (! CryptoRuntimeSettings::get('history_enabled')) {
            $this->failure($monitor, 'history_scanner_disabled');

            return false;
        }
        if ($monitor->subscription_id === null) {
            $this->failure($monitor, 'missing_subscription_id');

            return false;
        }
        $monitor->update(['status' => 'cancelling']);
        $remote = $this->tatum->get($monitor->environment, $monitor->subscription_id);
        if ($remote !== null) {
            if (! $this->tatum->identifies($monitor, $remote) || ($remote['id'] ?? null) !== $monitor->subscription_id) {
                $this->failure($monitor, 'remote_identity_mismatch');

                return false;
            }
            $this->tatum->cancel($monitor->environment, $monitor->subscription_id);
        }
        $this->recordCancellation($monitor);

        return true;
    }

    private function recordCancellation(CryptoAddressMonitor $monitor): void
    {
        DB::transaction(function () use ($monitor): void {
            $request = CryptoPaymentRequest::query()->forMerchant($monitor->merchant_id)->findOrFail($monitor->crypto_payment_request_id);
            Merchant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($monitor->merchant_id);
            Order::query()->withoutGlobalScopes()->where('merchant_id', $monitor->merchant_id)->lockForUpdate()->findOrFail($request->order_id);
            $monitor->update(['status' => 'cold', 'cancelled_at' => $monitor->cancelled_at ?? now(), 'last_error_code' => null, 'next_attempt_at' => null]);
            $first = CryptoAddressMonitor::query()->forMerchant($monitor->merchant_id)
                ->whereIn('crypto_payment_request_id', CryptoPaymentRequest::query()->forMerchant($monitor->merchant_id)->where('order_id', $request->order_id)->select('id'))
                ->whereNotNull('cancelled_at')->min('cancelled_at');
            $this->checks->schedule($monitor->merchant_id, $request->order_id, CarbonImmutable::parse($first));
        }, 3);
    }

    private function failure(CryptoAddressMonitor $monitor, string $code): void
    {
        $monitor->refresh();
        $attempts = $monitor->attempts + 1;
        $monitor->update([
            'status' => in_array($monitor->status, ['active', 'cancelling'], true) ? $monitor->status : 'error',
            'attempts' => $attempts, 'last_error_code' => $code,
            'next_attempt_at' => now()->addSeconds(min(3600, 30 * (2 ** min(7, $attempts - 1)))),
        ]);
    }

    private function ttl(CryptoPaymentRequest $request): int
    {
        $overrides = SystemConfig::getArray('crypto.subscription_ttl_overrides');
        $value = $overrides[$request->network.':'.$request->asset] ?? SystemConfig::get('crypto.subscription_ttl_seconds');
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^[1-9][0-9]{0,6}$/D', (string) $value)) {
            throw new DomainException('Subscription duration must be explicitly configured.');
        }

        return (int) $value;
    }

    private function positiveSetting(string $key): int
    {
        $value = SystemConfig::get($key);
        if (! is_string($value) || ! preg_match('/^[1-9][0-9]{0,6}$/D', $value)) {
            throw new DomainException('Subscription safety settings must be explicitly configured.');
        }

        return (int) $value;
    }

    private function assertEnabled(): void
    {
        if (! CryptoRuntimeSettings::get('subscriptions_enabled')) {
            throw new DomainException('Tatum subscriptions are disabled.');
        }
    }
}
