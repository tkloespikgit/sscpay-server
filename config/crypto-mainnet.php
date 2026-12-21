<?php

// A new deployment never inherits mainnet access from a restored database.
$assets = static fn (string $name): array => array_values(array_filter(array_map(
    'trim', explode(',', (string) env('SSCPAY_MAINNET_'.$name, ''))
)));

return [
    'btc_xpub_scopes' => $assets('BTC_XPUB_SCOPES'),
    'approvals' => $assets('APPROVALS'),
    'checkout' => $assets('CHECKOUT'),
    'sweep' => $assets('SWEEP'),
    'automatic' => $assets('AUTOMATIC'),
];
