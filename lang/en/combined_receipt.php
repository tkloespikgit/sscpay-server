<?php

return [
    'conflict' => 'This transaction does not match or has already been used. Check its reference, currency and amount.',
    'changed' => 'Payment progress has changed or the order is ineligible. Refresh and check the order.',
    'original_paid' => 'The original payment was received. No manual receipt was added. Refresh the order and check for a duplicate payment.',
    'unresolved' => 'The original payment could not be verified as unpaid. No receipt was added. Check the payment status and try again.',
    'reused' => 'This order or payment reference has already been used.',
    'invalid_order' => 'Enter the system number of a separate paid fiat order for this merchant with matching currency and amount and no reversals or disputes.',
    'review' => 'Review the refund, chargeback, dispute or inconsistent payment records first.',
    'upload' => 'The receipt could not be saved. Please try again.',
    'no_balance' => 'Check the original payment record. Manual receipts cannot be adjusted directly.',
];
