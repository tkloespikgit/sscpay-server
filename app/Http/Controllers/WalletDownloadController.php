<?php

namespace App\Http\Controllers;

use App\Services\WalletReleaseService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class WalletDownloadController extends Controller
{
    public function __invoke(string $version, string $platform, string $part, WalletReleaseService $releases): BinaryFileResponse
    {
        $path = $releases->downloadPath($version, $platform, $part);
        abort_if($path === null, 404);

        return response()->download($path, basename($path), [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }
}
