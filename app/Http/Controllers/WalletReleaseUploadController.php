<?php

namespace App\Http\Controllers;

use App\Filament\Pages\WalletRelease;
use App\Services\WalletArtifactPublisher;
use App\Services\WalletReleaseUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class WalletReleaseUploadController extends Controller
{
    public function __invoke(Request $request, WalletReleaseUpload $uploads): JsonResponse
    {
        abort_unless(WalletRelease::canAccess(), 403);
        $data = $request->validate([
            'upload' => ['required', 'uuid'],
            'version' => ['required', 'string', 'max:80'],
            'size' => ['required', 'integer', 'min:1', 'max:'.WalletArtifactPublisher::MAX_BUNDLE_BYTES],
            'offset' => ['required', 'integer', 'min:0', 'lt:size'],
            'chunk' => ['required', 'file', 'max:'.(WalletReleaseUpload::CHUNK_BYTES / 1024)],
        ]);

        $userId = (int) $request->user()->getAuthIdentifier();
        try {
            $result = $uploads->append($userId, $data['upload'], $data['version'], (int) $data['size'],
                (int) $data['offset'], $data['chunk']->getContent());
        } catch (Throwable $exception) {
            Log::warning('钱包上传或发布失败。', ['user_id' => $userId, 'exception' => $exception::class]);

            return response()->json(['status' => 'invalid'], 422);
        }

        if ($result['status'] === 'published') {
            rescue(fn () => Log::info('钱包签名包已发布。', ['user_id' => $userId, 'version' => $result['version']]), report: false);
            $request->session()->flash('wallet_published', $result['version']);
        }

        return response()->json($result, in_array($result['status'], ['uploading', 'published'], true) ? 200 : 409);
    }
}
