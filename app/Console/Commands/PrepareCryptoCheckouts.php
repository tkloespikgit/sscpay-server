<?php

namespace App\Console\Commands;

use App\Models\CryptoCheckout;
use App\Services\CryptoCheckoutService;
use App\Support\CryptoCheckoutFailure;
use App\Support\CryptoCheckoutGuard;
use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Log;

class PrepareCryptoCheckouts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'crypto:prepare-checkouts {--limit=5 : Maximum checkouts per invocation}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '准备链上付款页、补查历史并恢复订阅或显式重新报价';

    /**
     * Execute the console command.
     */
    public function handle(CryptoCheckoutService $service): int
    {
        if (! CryptoCheckoutGuard::operational()) {
            $this->info('Crypto checkout is disabled.');

            return self::SUCCESS;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 50]]);
        if ($limit === false) {
            $this->error('Limit must be between 1 and 50.');

            return self::INVALID;
        }
        $checkouts = CryptoCheckout::query()->withoutGlobalScopes()
            ->leftJoin('orders', function (JoinClause $join): void {
                $join->on('orders.id', '=', 'crypto_checkouts.order_id')
                    ->on('orders.merchant_id', '=', 'crypto_checkouts.merchant_id');
            })
            ->where('crypto_checkouts.status', 'checking')->where('crypto_checkouts.next_attempt_at', '<=', now())
            ->orderBy('crypto_checkouts.next_attempt_at')->orderBy('crypto_checkouts.id')->limit($limit)
            ->get(['crypto_checkouts.*', 'orders.order_no', 'orders.merchant_order_no']);
        $failed = 0;
        $processed = 0;
        $deadline = microtime(true) + 45;
        foreach ($checkouts as $checkout) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $processed++;
            try {
                $service->process($checkout->merchant_id, $checkout->order_id);
                $checkout->refresh();
                $this->line('Crypto checkout '.$checkout->id.': '.$checkout->status.' ('.$checkout->phase.').');
            } catch (\Throwable $error) {
                $failed++;
                $details = CryptoCheckoutFailure::diagnostics($error);
                if ($error instanceof CryptoCheckoutFailure) {
                    $details['preparation_failures'] = $error->preparationFailures;
                    $details['retry_exhausted'] = $error->exhausted;
                }
                Log::error('Crypto checkout preparation failed for order.', [
                    'order_no' => $checkout->order_no,
                    'merchant_order_no' => $checkout->merchant_order_no,
                    'merchant_id' => $checkout->merchant_id,
                    'order_id' => $checkout->order_id,
                    'checkout_id' => $checkout->id,
                    'phase_at_start' => $checkout->phase,
                    ...$details,
                ]);
                $outcome = match (true) {
                    ! $error instanceof CryptoCheckoutFailure => 'failed.',
                    $error->exhausted => 'stopped after '.CryptoCheckout::MAX_PREPARATION_RETRIES.' retries.',
                    default => 'will retry.',
                };
                $this->error('Crypto checkout '.$checkout->id.' '.$outcome);
                $this->line('Cause: '.$details['exception'].' at '.$details['source'].'.');
                if (isset($details['provider_http_status'])) {
                    $this->line('Provider HTTP status: '.$details['provider_http_status'].'.');
                }
            }
        }
        $this->info('Processed '.$processed.' checkout(s); '.$failed.' failed.');
        if ($processed === 0) {
            $next = CryptoCheckout::query()->withoutGlobalScopes()->where('status', 'checking')->min('next_attempt_at');
            $this->line($next === null ? 'No checkout is scheduled for preparation.' : 'Next checkout attempt: '.$next.' ('.config('app.timezone').').');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
