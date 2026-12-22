<?php

// Platform wallets use Admin switches, channel authorization and verified releases.
// The checkout, sweep, automatic and approval lists only apply to merchant-owned wallets.
// Preserve invalid entries (including "0") so a typo cannot open all assets.
$checkout = env('SSCPAY_MAINNET_CHECKOUT', '');
$assets = static fn (string $name): array => array_values(array_filter(array_map(
    'trim', explode(',', (string) env('SSCPAY_MAINNET_'.$name, ''))
)));

return [
    'btc_xpub_scopes' => $assets('BTC_XPUB_SCOPES'),
    'approvals' => $assets('APPROVALS'),
    'checkout' => $checkout === '' ? [] : array_map('trim', explode(',', (string) $checkout)),
    'sweep' => $assets('SWEEP'),
    'automatic' => $assets('AUTOMATIC'),
];
