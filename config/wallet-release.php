<?php

$branch = env('WALLET_RELEASE_BRANCH');
$channel = env('WALLET_RELEASE_CHANNEL', $branch ?? 'main');

// Public verification keys only. The private signing keys stay in separate GitHub environments.
$releaseKeys = [
    'dev' => 'sL0zQJMR5KOSLU5EAkxtoZ9OHmElvSfhollAykk8d64=',
    'main' => 'wRh+9m+wKOBuv1pkTj91SWk9LDnggwhk5O6HMCgJb1Q=',
];
$useSiteOss = $branch === $channel && isset($releaseKeys[$channel])
    && filled(env('OSS_BUCKET')) && blank(env('WALLET_OSS_BUCKET'));
$disk = env('WALLET_RELEASE_DISK', $useSiteOss ? 'oss' : 'local');

return [
    'channel' => $channel,
    'tree' => env('WALLET_RELEASE_TREE'),
    'package' => base_path('wallet/package.json'),
    'public_key' => env('WALLET_RELEASE_PUBLIC_KEY', $useSiteOss && $disk === 'oss' ? $releaseKeys[$channel] : null),
    'disk' => $disk,
    'directory' => storage_path('app/private/wallet-releases'),
    'oss' => [
        'bucket' => env('WALLET_OSS_BUCKET'),
        'region' => env('WALLET_OSS_REGION'),
        'prefix' => env('WALLET_OSS_PREFIX', ''),
        'access_key_id' => env('WALLET_OSS_ACCESS_KEY_ID'),
        'access_key_secret' => env('WALLET_OSS_ACCESS_KEY_SECRET'),
    ],
];
