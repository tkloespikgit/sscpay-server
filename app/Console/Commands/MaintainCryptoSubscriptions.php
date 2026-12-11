<?php

namespace App\Console\Commands;

use App\Models\CryptoAddressMonitor;
use App\Services\CryptoAddressMonitorService;
use App\Services\TatumSubscriptionClient;
use App\Support\CryptoRuntimeSettings;
use Illuminate\Console\Command;
use Throwable;

class MaintainCryptoSubscriptions extends Command
{
    protected $signature = 'crypto:maintain-subscriptions {--limit=5 : Maximum monitors processed per invocation}
        {--sync-hmac= : Force HMAC synchronization only, for mainnet or testnet}';

    protected $description = '维护待创建或到期的 Tatum 地址订阅，也可单独同步指定环境的 HMAC';

    public function handle(CryptoAddressMonitorService $service, TatumSubscriptionClient $tatum): int
    {
        $syncHmac = $this->input->hasParameterOption('--sync-hmac');
        if (! CryptoRuntimeSettings::get('subscriptions_enabled')) {
            $this->info('Tatum subscriptions are disabled.');

            return $syncHmac ? self::FAILURE : self::SUCCESS;
        }
        if ($syncHmac) {
            $environment = $this->option('sync-hmac');
            if (! in_array($environment, ['mainnet', 'testnet'], true)) {
                $this->error('Choose mainnet or testnet for --sync-hmac.');

                return self::INVALID;
            }
            try {
                $tatum->enableHmac($environment, force: true);
            } catch (Throwable) {
                $this->error('HMAC synchronization failed for '.$environment.'. Check the Tatum credentials and provider status.');

                return self::FAILURE;
            }
            $this->info('HMAC synchronized for '.$environment.'.');

            return self::SUCCESS;
        }
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ($limit === false) {
            $this->error('Limit must be between 1 and 100.');

            return self::INVALID;
        }
        $monitors = CryptoAddressMonitor::query()->withoutGlobalScopes()->forIndependentMaintenance()
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->where(fn ($query) => $query->whereIn('status', ['preparing', 'creating', 'error', 'cancelling'])
                ->orWhere(fn ($active) => $active->where('status', 'active')->where('expires_at', '<=', now())))
            ->orderBy('id')->limit($limit)->get(['id', 'merchant_id']);
        $failed = 0;
        foreach ($monitors as $monitor) {
            try {
                if (! $service->synchronize((int) $monitor->merchant_id, (int) $monitor->id)) {
                    $failed++;
                }
            } catch (Throwable) {
                $failed++;
                $this->error('Subscription maintenance failed for monitor '.$monitor->id.'.');
            }
        }
        $this->info('Processed '.$monitors->count().' monitor(s); '.$failed.' failed or require safety checks.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
