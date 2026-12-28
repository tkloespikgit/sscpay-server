<?php

namespace App\Exceptions;

final class UnsettledReversalException extends BalanceOperationException
{
    public function __construct(public readonly int $merchantId)
    {
        parent::__construct(__('settlement.errors.unsettled_reversal'));
    }
}
