<?php

$branch = env('WALLET_RELEASE_BRANCH');
$channel = env('WALLET_RELEASE_CHANNEL', $branch ?? 'main');

// Only the channel's public verification key belongs on the payment server.
$releaseKeys = [
    'dev' => 'sL0zQJMR5KOSLU5EAkxtoZ9OHmElvSfhollAykk8d64=',
    'main' => 'wRh+9m+wKOBuv1pkTj91SWk9LDnggwhk5O6HMCgJb1Q=',
];

return [
    'branch' => $branch,
    'channel' => $channel,
    'tree' => env('WALLET_RELEASE_TREE'),
    'package' => base_path('wallet/package.json'),
    'public_key' => env('WALLET_RELEASE_PUBLIC_KEY', $branch === $channel ? ($releaseKeys[$channel] ?? null) : null),
    'directory' => storage_path('app/private/wallet-releases'),
];
