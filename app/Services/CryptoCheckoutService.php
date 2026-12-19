<?php

namespace App\Services;

use App\Models\CryptoAddressMonitor;
use App\Models\CryptoCheckout;
use App\Models\CryptoPaymentRequest;
use App\Models\Merchant;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Support\CryptoCheckoutFailure;
use App\Support\CryptoCheckoutGuard;
use App\Support\CryptoNetworkPolicy;
use App\Support\CryptoVerificationPolicy;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Durable public checkout work. External reads run only in the bounded background consumer. */
final class CryptoCheckoutService
{
    public function __construct(
        private readonly CryptoPaymentRequestService $requests,
        private readonly CryptoPaymentConfigurationService $configuration,
        private readonly CryptoAddressMonitorService $monitors,
        private readonly CryptoBlockHistoryService $blocks,
        private readonly CryptoHistoryScanService $history,
        private readonly CryptoSettlementService $settlement,
    ) {}

    public function initialize(Order $order): void
    {
        if (! CryptoCheckoutGuard::enabled() || ! CryptoCheckoutGuard::available($order)) {
            throw new DomainException('Crypto checkout is unavailable.');
        }
        $method = PaymentMethod::query()->forMerchant($order->merchant_id)->findOrFail($order->payment_method_id);
        if (! CryptoNetworkPolicy::allowsCheckout($method, $order->merchant_id)) {
            throw new DomainException('Crypto checkout is unavailable.');
        }
        $this->configuration->validate($method->only(['payment_type', 'config_map_id', 'config']), $method);
        $fees = $method->configurationForMerchant($order->merchant);
        CryptoCheckout::query()->forMerchant($order->merchant_id)->firstOrCreate(['order_id' => $order->id], [
            'merchant_id' => $order->merchant_id, 'payment_method_id' => $method->id,
            'fee_snapshot' => ['fee_percent' => (string) $fees['fee_percent'], 'fee_fixed' => (string) $fees['fee_fixed']],
            'status' => 'unopened', 'requested_at' => now(), 'next_attempt_at' => null,
        ]);
        $order->update(['pay_url' => rtrim((string) config('app.url'), '/').route('payment.show', $order->payment_link_token, false)]);
    }

    /** A browser request records intent only; stale tabs cannot replace a newer quote. */
    public function open(int $merchantId, int $orderId, string $action, ?int $expectedRequestId): void
    {
        if (! in_array($action, ['open', 'requote'], true)) {
            throw new DomainException('Unknown checkout action.');
        }
        $lock = Cache::lock('crypto-checkout:'.$orderId, 600);
        if (! $lock->get()) {
            return;
        }
        try {
            DB::transaction(function () use ($merchantId, $orderId, $action, $expectedRequestId): void {
                [$order, $checkout] = $this->locked($merchantId, $orderId);
                if (! CryptoCheckoutGuard::available($order) || $checkout->current_request_id !== $expectedRequestId) {
                    throw new DomainException('Checkout is unavailable or the quote changed.');
                }
                if ($checkout->status === 'unopened' && $action === 'open') {
                    $checkout->update(['status' => 'checking', 'phase' => 'allocate',
                        'requested_at' => now(), 'next_attempt_at' => now(), 'error_code' => null]);

                    return;
                }
                if (in_array($checkout->status, ['checking', 'failed'], true) || ($action === 'open' && $checkout->requested_at->gt(now()->subSeconds(30)))) {
                    return;
                }
                $current = $this->current($checkout);
                if ($action === 'requote' && (! $current || $current->expires_at->isFuture())) {
                    throw new DomainException('A valid quote cannot be replaced.');
                }
                $reuseSubscription = $action === 'open' && $this->subscriptionIsLive($current);
                if ($reuseSubscription && $checkout->status === 'ready'
                    && $checkout->ready_at !== null && $checkout->handoff_at !== null && $current?->status === 'ready'
                    && CryptoCheckoutGuard::requests($order)->every(fn ($request) => CryptoCheckoutGuard::covered($request, $checkout->handoff_at))) {
                    return;
                }
                $requestedAt = now();
                $checkout->update([
                    'action' => $action, 'phase' => $reuseSubscription ? 'handoff' : 'backfill', 'status' => 'checking',
                    'requested_at' => $requestedAt, 'handoff_at' => $reuseSubscription ? $requestedAt : null,
                    'ready_at' => null, 'next_attempt_at' => $requestedAt, 'error_code' => null,
                ]);
                $this->requireCoverage($order);
            }, 3);
        } finally {
            $lock->release();
        }
    }

    public function process(int $merchantId, int $orderId): void
    {
        if (! CryptoCheckoutGuard::operational()) {
            return;
        }
        $lock = Cache::lock('crypto-checkout:'.$orderId, 600);
        if (! $lock->get()) {
            return;
        }
        try {
            $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchantId)->findOrFail($orderId);
            $checkout = CryptoCheckout::query()->forMerchant($merchantId)->where('order_id', $orderId)->firstOrFail();
            if ($checkout->status !== 'checking' || $checkout->next_attempt_at?->isFuture()) {
                return;
            }
            $checkout->update(['next_attempt_at' => now()->addSeconds(30), 'error_code' => null]);
            if (! CryptoCheckoutGuard::available($order, allowVerifying: $checkout->current_request_id !== null)) {
                $checkout->update(['status' => $order->paid_at ? 'paid' : 'blocked', 'next_attempt_at' => null]);

                return;
            }
            $current = $this->current($checkout);
            if (! $current) {
                $current = $this->prepareNext($order, $checkout);
            }
            $monitor = $current->current_monitor_id === null
                ? $this->monitors->prepare($merchantId, $current->id, historyOnly: true)
                : CryptoAddressMonitor::query()->forMerchant($merchantId)->where('crypto_payment_request_id', $current->id)
                    ->findOrFail($current->current_monitor_id);
            if ($checkout->phase === 'subscribing' && $monitor->status === 'cold' && $current->expires_at->isFuture()) {
                $this->beginHistory($order, 'backfill');
                $checkout->refresh();
            }
            $waitingForSubscription = $checkout->phase === 'subscribing' && $current->expires_at->isFuture();
            $since = match ($checkout->phase) {
                'handoff' => $checkout->handoff_at,
                'subscribing' => $current->expires_at,
                default => $checkout->requested_at,
            };
            $deadline = microtime(true) + 35;
            foreach (CryptoCheckoutGuard::requests($order) as $request) {
                if (! $waitingForSubscription && ! $this->coverHistory($request, $since, $deadline)) {
                    return;
                }
                $this->settlement->settle($merchantId, $request->id);
            }
            $order->refresh();
            $current->refresh();
            if ($order->paid_at !== null) {
                $checkout->update(['status' => 'paid', 'next_attempt_at' => null]);

                return;
            }
            if ($checkout->phase === 'subscribing' && ! $current->expires_at->isFuture()) {
                if (! $waitingForSubscription) {
                    $checkout->update(['status' => 'expired', 'next_attempt_at' => null]);
                }

                return;
            }
            $needsFirstHandoff = $waitingForSubscription && isset($current->quote_snapshot['derivation_block_hash']);
            if (! $needsFirstHandoff && CryptoCheckoutGuard::requests($order)->contains(fn ($request) => CryptoCheckoutGuard::hasEvidence($request))) {
                return;
            }
            if (! $current->expires_at->isFuture()) {
                if ($checkout->action !== 'requote') {
                    $checkout->update(['status' => 'expired', 'next_attempt_at' => null]);

                    return;
                }
                CryptoCheckoutGuard::assertRequote($order, $current->id);
                $current = $this->prepareNext($order, $checkout, $current->id);
                $this->monitors->prepare($merchantId, $current->id);

                return;
            }
            if (! in_array($checkout->phase, ['subscribing', 'handoff'], true)) {
                $monitor = $this->monitors->prepare($merchantId, $current->id);
                $checkout->update(['phase' => 'subscribing']);
            }
            try {
                $active = $this->monitors->checkActive($merchantId, $monitor->id, synchronize: $checkout->phase === 'subscribing', failureCode: $failureCode);
            } catch (Throwable $error) {
                $retry = $this->subscriptionRetry($monitor, $current);
                throw $error;
            }
            if (! $active) {
                $retry = $this->subscriptionRetry($monitor, $current);
                if ($failureCode === null) {
                    $checkout->update($retry);
                } else {
                    $failure = $this->recordPreparationFailure($merchantId, $orderId, new DomainException('Subscription check failed: '.$failureCode.'.'), $retry);
                    if ($failure->exhausted) {
                        throw $failure;
                    }
                }

                return;
            }
            if ($checkout->phase === 'subscribing') {
                $this->beginHistory($order, 'handoff');

                return;
            }
            DB::transaction(function () use ($merchantId, $orderId): void {
                [$order, $checkout] = $this->locked($merchantId, $orderId);
                if ($checkout->status !== 'checking') {
                    return;
                }
                $current = $this->current($checkout);
                $monitor = $current ? CryptoAddressMonitor::query()->forMerchant($merchantId)
                    ->where('crypto_payment_request_id', $current->id)->lockForUpdate()->find($current->current_monitor_id) : null;
                if (! CryptoCheckoutGuard::available($order) || ! $current?->expires_at->isFuture()
                    || $monitor?->status !== 'active' || ! $monitor->expires_at?->isFuture()
                    || CryptoCheckoutGuard::requests($order)->contains(fn ($request) => CryptoCheckoutGuard::hasEvidence($request)
                        || ! CryptoCheckoutGuard::covered($request, $checkout->handoff_at))) {
                    return;
                }
                $current->update(['status' => 'ready']);
                $checkout->update(['status' => 'ready', 'ready_at' => now(), 'next_attempt_at' => null, 'error_code' => null]);
            }, 3);
        } catch (LockTimeoutException) {
            CryptoCheckout::query()->forMerchant($merchantId)->where('order_id', $orderId)->where('status', 'checking')
                ->update(['next_attempt_at' => now()->addSeconds(30)]);
        } catch (CryptoCheckoutFailure $failure) {
            throw $failure;
        } catch (Throwable $error) {
            throw $this->recordPreparationFailure($merchantId, $orderId, $error, $retry ?? ['next_attempt_at' => now()->addMinute()]);
        } finally {
            $lock->release();
        }
    }

    /** @param array{next_attempt_at: CarbonInterface, phase?: string, handoff_at?: null} $retry */
    private function recordPreparationFailure(int $merchantId, int $orderId, Throwable $error, array $retry): CryptoCheckoutFailure
    {
        return DB::transaction(function () use ($merchantId, $orderId, $error, $retry): CryptoCheckoutFailure {
            $checkout = CryptoCheckout::query()->forMerchant($merchantId)->where('order_id', $orderId)
                ->where('status', 'checking')->lockForUpdate()->first();
            if ($checkout === null) {
                throw new DomainException('Crypto checkout is unavailable.', previous: $error);
            }

            $failure = new CryptoCheckoutFailure($checkout->preparation_failures + 1, $error);
            if ($failure->exhausted) {
                $retry['status'] = 'failed';
                $retry['next_attempt_at'] = null;
            }
            $checkout->update([...$retry, 'preparation_failures' => $failure->preparationFailures,
                'error_code' => $failure->exhausted ? 'preparation_exhausted' : 'preparation_retry']);

            return $failure;
        }, 3);
    }

    private function coverHistory(CryptoPaymentRequest $request, ?CarbonInterface $since, float $deadline): bool
    {
        for ($i = 0; $i < 5 && ! CryptoCheckoutGuard::covered($request, $since) && microtime(true) < $deadline; $i++) {
            if (! $this->history->scan($request->network, $request->merchant_id, $request->id)) {
                break;
            }
            $request->refresh();
        }

        return CryptoCheckoutGuard::covered($request, $since);
    }

    /** @return array{phase: string, handoff_at: null, next_attempt_at: CarbonInterface} */
    private function subscriptionRetry(CryptoAddressMonitor $monitor, CryptoPaymentRequest $current): array
    {
        $retryAt = $monitor->refresh()->next_attempt_at ?? now()->addSeconds(30);

        return ['phase' => 'subscribing', 'handoff_at' => null, 'next_attempt_at' => $retryAt->min($current->expires_at)];
    }

    private function beginHistory(Order $order, string $phase): void
    {
        DB::transaction(function () use ($order, $phase): void {
            [$lockedOrder, $checkout] = $this->locked($order->merchant_id, $order->id);
            if ($checkout->status !== 'checking') {
                return;
            }
            $checkout->update(['phase' => $phase, 'handoff_at' => $phase === 'handoff' ? now() : null, 'next_attempt_at' => now()]);
            $this->requireCoverage($lockedOrder, restart: $phase === 'handoff');
        }, 3);
    }

    private function prepareNext(Order $order, CryptoCheckout $checkout, ?int $predecessorId = null): CryptoPaymentRequest
    {
        $request = CryptoPaymentRequest::query()->forMerchant($order->merchant_id)->where('order_id', $order->id)
            ->where('replaces_request_id', $predecessorId)->first();
        if (! $request) {
            $method = PaymentMethod::query()->forMerchant($order->merchant_id)->findOrFail($order->payment_method_id);
            if (! CryptoNetworkPolicy::allowsCheckout($method, $order->merchant_id)) {
                throw new DomainException('Crypto checkout is unavailable.');
            }
            $config = $this->configuration->validate($method->only(['payment_type', 'config_map_id', 'config']), $method)['config'];
            $policy = CryptoVerificationPolicy::snapshot($config['network']);
            $this->blocks->assertNetwork($config['network'], $policy['genesis_hash'] ?? null);
            $head = $this->blocks->head($config['network']);
            $request = $this->requests->prepareAllocated($order->merchant_id, $order->id, $method->id,
                hash('sha256', 'checkout:'.$order->id.':'.($predecessorId ?? 'initial')), $head['height'], $predecessorId,
                Str::after($head['hash'], '0x'), str_starts_with($config['network'], 'tron-') ? $head['time']->getTimestampMs() : null, $config['network']);
        }
        DB::transaction(function () use ($order, $request): void {
            [, $checkout] = $this->locked($order->merchant_id, $order->id);
            if ($checkout->current_request_id === $request->id) {
                return;
            }
            $checkout->update(['current_request_id' => $request->id, 'action' => 'open', 'phase' => 'backfill',
                'handoff_at' => null, 'ready_at' => null, 'next_attempt_at' => now()]);
        }, 3);
        $checkout->refresh();

        return $request;
    }

    private function subscriptionIsLive(?CryptoPaymentRequest $request): bool
    {
        if ($request === null || ! $request->expires_at->isFuture() || $request->current_monitor_id === null) {
            return false;
        }
        $monitor = CryptoAddressMonitor::query()->forMerchant($request->merchant_id)
            ->where('crypto_payment_request_id', $request->id)
            ->find($request->current_monitor_id);

        return $monitor?->status === 'active' && $monitor->expires_at?->isFuture();
    }

    private function current(CryptoCheckout $checkout): ?CryptoPaymentRequest
    {
        return $checkout->current_request_id === null ? null : CryptoPaymentRequest::query()->forMerchant($checkout->merchant_id)
            ->where('order_id', $checkout->order_id)->where('payment_method_id', $checkout->payment_method_id)->findOrFail($checkout->current_request_id);
    }

    /** @return array{Order, CryptoCheckout} */
    private function locked(int $merchantId, int $orderId): array
    {
        Merchant::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($merchantId);
        $order = Order::query()->withoutGlobalScopes()->where('merchant_id', $merchantId)->lockForUpdate()->findOrFail($orderId);
        $checkout = CryptoCheckout::query()->forMerchant($merchantId)->where('order_id', $orderId)->lockForUpdate()->firstOrFail();

        return [$order, $checkout];
    }

    private function requireCoverage(Order $order, bool $restart = false): void
    {
        $changes = ['history_checked_at' => null, 'history_next_attempt_at' => now()];
        if ($restart) {
            // A scan already in flight may have pinned its chain head before subscription activation.
            $changes['history_query_state'] = json_encode(['restart' => (string) Str::uuid()], JSON_THROW_ON_ERROR);
        }
        CryptoPaymentRequest::query()->forMerchant($order->merchant_id)->where('order_id', $order->id)
            ->update($changes);
    }
}
