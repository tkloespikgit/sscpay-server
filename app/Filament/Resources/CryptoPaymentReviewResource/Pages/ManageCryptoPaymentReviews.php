<?php

namespace App\Filament\Resources\CryptoPaymentReviewResource\Pages;

use App\Filament\Resources\CryptoPaymentReviewResource;
use App\Filament\Support\InteractsWithCryptoReceipt;
use Filament\Resources\Pages\ManageRecords;

class ManageCryptoPaymentReviews extends ManageRecords
{
    use InteractsWithCryptoReceipt;

    protected static string $resource = CryptoPaymentReviewResource::class;
}
