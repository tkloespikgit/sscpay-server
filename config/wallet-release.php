<?php

$branch = env('WALLET_RELEASE_BRANCH');
$channel = env('WALLET_RELEASE_CHANNEL', $branch ?? 'main');

// Public verification keys only. The private signing keys stay in separate GitHub environments.
$releaseKeys = [
    'dev' => 'sL0zQJMR5KOSLU5EAkxtoZ9OHmElvSfhollAykk8d64=',
    'main' => 'wRh+9m+wKOBuv1pkTj91SWk9LDnggwhk5O6HMCgJb1Q=',
];

return [
    'channel' => $channel,
    'tree' => env('WALLET_RELEASE_TREE'),
    'package' => base_path('wallet/package.json'),
    'public_key' => env('WALLET_RELEASE_PUBLIC_KEY', $branch === $channel ? ($releaseKeys[$channel] ?? null) : null),
    // Existing deployments with WALLET_RELEASE_DISK=oss switch to GitHub on their next deploy.
    'disk' => env('WALLET_RELEASE_DISK') === 'local' ? 'local' : 'github',
    'directory' => storage_path('app/private/wallet-releases'),
];
