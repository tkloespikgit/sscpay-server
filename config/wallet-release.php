<?php

return [
    'package' => base_path('wallet/package.json'),
    'public_key' => env('WALLET_RELEASE_PUBLIC_KEY'),
    'disk' => env('WALLET_RELEASE_DISK', 'local'),
    'directory' => storage_path('app/private/wallet-releases'),
    'oss' => [
        'bucket' => env('WALLET_OSS_BUCKET'),
        'region' => env('WALLET_OSS_REGION'),
        'prefix' => env('WALLET_OSS_PREFIX', ''),
        'access_key_id' => env('WALLET_OSS_ACCESS_KEY_ID'),
        'access_key_secret' => env('WALLET_OSS_ACCESS_KEY_SECRET'),
    ],
];
