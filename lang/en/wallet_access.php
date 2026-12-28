<?php

return [
    'device_name_invalid' => 'Use up to 64 characters without line breaks or control characters for the device name.',
    'resume_invalid' => 'Cannot resume this device. Refresh and check the pause status and device fingerprint. Revoke access and pair again if the device is invalid or cannot be verified.',
    'invalid' => 'The merchant has no eligible assignment or historical address. Refresh and try again.',
    'batch_invalid' => 'Select up to five assets for the same wallet, network environment and access scope, one channel per asset. Handle paused sweep access and device replacements separately.',
    'origin' => 'Set WALLET_BASE_URL to the HTTPS origin of the wallet service or leave it empty to use APP_URL. Enable Sodium in PHP.',
    'historical' => 'Historical merchant #:id',
    'large' => 'The manifest exceeds 5,000 addresses or 8 MiB. Pair a read-only device for paginated sync.',
    'unverified' => 'A historical binding or snapshot could not be verified. Sync stopped for manual review.',
];
