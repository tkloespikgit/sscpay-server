<?php

namespace App\Console\Commands;

use App\Models\CryptoWebhookReceipt;
use App\Services\CryptoBlockHistoryService;
use App\Services\CryptoReceiptVerificationService;
use App\Support\CryptoRuntimeSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\Cache;
use Throwable;

class VerifyCryptoReceipts extends Command
{
    protected $signature = 'crypto:verify-receipts {--limit=25 : Maximum receipts processed per invocation}';

    protected $description = '核验链上回调线索与确认状态；不直接记账或更新订单支付事实';

    public function handle(CryptoReceiptVerificationService $service, CryptoBlockHistoryService $blocks): int
    {
        if (! CryptoRuntimeSettings::get('verification_enabled')) {
            $this->info('Crypto receipt verification is disabled.');

            return self::SUCCESS;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($limit === false) {
            $this->error('Limit must be between 1 and 100.');

            return self::INVALID;
        }
        $started = microtime(true);
        $headFailures = $this->wakeConfirmations($blocks, $started + 5);
        $oldestDue = 'MIN(COALESCE(next_attempt_at, received_at))';
        $receipts = CryptoWebhookReceipt::query()->withoutGlobalScopes()->whereIn('status', ['pending', 'confirming'])
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->select('merchant_id')->selectRaw('MIN(id) AS id')
            ->groupBy('merchant_id', 'crypto_payment_request_id', 'transaction_hash')
            ->orderByRaw("CASE WHEN {$oldestDue} <= ? THEN {$oldestDue} ELSE ? END", [now()->subMinutes(2), now()])
            ->orderByRaw("MAX(CASE WHEN status = 'confirming' AND confirmation_target_height IS NOT NULL AND last_error_code IS NULL THEN 1 ELSE 0 END) DESC")
            ->orderByRaw($oldestDue)->orderBy('id')->limit($limit)->get();
        $failed = $headFailures;
        $processed = 0;
        $deadline = $started + 45;
        foreach ($receipts as $receipt) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $receipt->refresh();
            if (! in_array($receipt->status, ['pending', 'confirming'], true) || $receipt->next_attempt_at?->isFuture()) {
                continue;
            }
            $processed++;
            try {
                if (! $service->process((int) $receipt->merchant_id, (int) $receipt->id)) {
                    $failed++;
                }
            } catch (Throwable) {
                $failed++;
                $this->error('Verification failed for receipt '.$receipt->id.'.');
            }
        }
        $this->info('Processed '.$processed.' receipt(s); '.$failed.' failed or locked.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function wakeConfirmations(CryptoBlockHistoryService $blocks, float $deadline): int
    {
        $waiting = CryptoWebhookReceipt::query()->withoutGlobalScopes()->where('crypto_webhook_receipts.status', 'confirming')
            ->whereNull('last_error_code')->whereNotNull('confirmation_target_height')->where('next_attempt_at', '>', now());
        $networks = (clone $waiting)->join('crypto_payment_requests as requests', function (JoinClause $join): void {
            $join->on('requests.id', '=', 'crypto_webhook_receipts.crypto_payment_request_id')
                ->on('requests.merchant_id', '=', 'crypto_webhook_receipts.merchant_id');
        })->whereNull('requests.review_reason')->whereNull('requests.credited_at')
            ->distinct()->orderBy('requests.network')->pluck('requests.network');
        $failures = 0;
        $start = intdiv(now()->timestamp, 60);
        for ($i = 0; $i < $networks->count() && microtime(true) < $deadline; $i++) {
            $network = $networks[($start + $i) % $networks->count()];
            $key = 'crypto:confirmation-heights:'.$network;
            try {
                $heights = Cache::remember($key, 30, fn () => $blocks->confirmationHeights($network));
            } catch (Throwable) {
                Cache::put($key, false, 120);
                $this->error('Confirmation head unavailable for '.$network.'. Scheduled transaction checks remain due.');
                $failures++;

                continue;
            }
            if ($heights === false) {
                continue;
            }
            (clone $waiting)->where('confirmation_target_height', '<=', $heights['tip'])
                ->where('confirmation_block_height', '<=', $heights['finalized'])
                ->whereExists(fn ($request) => $request->selectRaw('1')->from('crypto_payment_requests')
                    ->whereColumn('id', 'crypto_webhook_receipts.crypto_payment_request_id')
                    ->whereColumn('merchant_id', 'crypto_webhook_receipts.merchant_id')
                    ->where('network', $network)->whereNull('review_reason')->whereNull('credited_at'))
                ->update(['next_attempt_at' => now()]);
        }

        return $failures;
    }
}
