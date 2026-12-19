<?php

namespace App\Observers;

use App\Models\Merchant;
use App\Services\CryptoWalletAccessService;
use App\Services\MerchantRoleProvisioningService;

class MerchantObserver
{
    public function created(Merchant $merchant): void
    {
        app(MerchantRoleProvisioningService::class)->provisionDefaultRoles($merchant);
    }

    public function updated(Merchant $merchant): void
    {
        if ($merchant->wasChanged('status') && ! $merchant->status) {
            app(CryptoWalletAccessService::class)->revokeFor($merchant);
        }
    }

    public function trashed(Merchant $merchant): void
    {
        app(CryptoWalletAccessService::class)->revokeFor($merchant);
    }
}
