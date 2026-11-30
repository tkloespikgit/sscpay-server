<?php

namespace App\Console\Commands;

use App\Services\GatewayPayerReceiptSync;
use Illuminate\Console\Command;

class SyncGatewayPayerReceipts extends Command
{
    protected $signature = 'gateway:sync-payer-receipts';

    protected $description = '归档付款站 PayPal、Stripe 渠道原文及付款人资料';

    public function handle(GatewayPayerReceiptSync $sync): int
    {
        return $sync->run() ? self::SUCCESS : self::FAILURE;
    }
}
