<?php

namespace App\Services;

use App\Support\WalletReleaseManifest;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class WalletArtifactDownload
{
    private const WORKFLOW = '.github/workflows/wallet-release.yml';

    /** Three installers up to 1 GiB each, plus manifests and ZIP overhead. */
    private const MAX_ARCHIVE = 3 * 1_073_741_824 + 1_048_576;

    /** The caller supplies a new file path inside a private directory and verifies the signed contents separately. */
    public function download(string $version, string $channel, string $destination): bool
    {
        try {
            $repo = (string) config('services.wallet_build.repository');
            $token = config('services.wallet_build.artifact_token') ?: config('services.wallet_build.token');
            if (! preg_match('~^[a-zA-Z0-9-]+/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$~D', $repo)
                || ! is_string($token) || blank($token)
                || ! WalletReleaseManifest::validVersion($version, $channel)
                || ! str_starts_with($destination, DIRECTORY_SEPARATOR)) {
                throw new RuntimeException;
            }

            $api = $this->request(2_097_152, 15)->baseUrl('https://api.github.com/repos/'.$repo.'/actions')
                ->withToken($token)->acceptJson()->withUserAgent('SSCPay-Wallet-Deploy')
                ->withHeader('X-GitHub-Api-Version', '2026-03-10');
            $name = 'sscpay-wallet-signed-'.$version;
            $list = $api->get('artifacts', ['name' => $name, 'per_page' => 10]);
            if (! $list->ok() || ! is_array($artifacts = $list->json('artifacts'))) {
                throw new RuntimeException;
            }

            foreach ($artifacts as $artifact) {
                $source = $artifact['workflow_run'] ?? [];
                if (($artifact['name'] ?? null) !== $name || ($artifact['expired'] ?? true) !== false
                    || ($source['head_branch'] ?? null) !== $channel
                    || ! is_int($source['repository_id'] ?? null)
                    || $source['repository_id'] !== ($source['head_repository_id'] ?? null)
                    || ! is_int($source['id'] ?? null) || $source['id'] < 1
                    || ! $this->trustedRun($api, $source, $repo, $channel)) {
                    continue;
                }

                $this->transfer($api, $artifact, $destination);

                return true;
            }

            return false;
        } catch (Throwable) {
            // HTTP exceptions may contain bearer credentials, response bodies or short-lived signed URLs.
            throw new RuntimeException('拉取钱包签名包失败，请检查 GitHub Actions 读取权限、网络和制品完整性。');
        }
    }

    private function request(int $limit, int $timeout): PendingRequest
    {
        return Http::withoutRedirecting()->connectTimeout(5)->timeout($timeout)->withOptions([
            'decode_content' => false,
            'progress' => static function (float $total, float $received) use ($limit): void {
                if (max($total, $received) > $limit) {
                    throw new RuntimeException;
                }
            },
        ]);
    }

    private function trustedRun(PendingRequest $api, array $source, string $repo, string $channel): bool
    {
        $response = $api->get('runs/'.$source['id']);
        if (! $response->ok() || ! is_array($run = $response->json())) {
            throw new RuntimeException;
        }

        return ($run['id'] ?? null) === $source['id']
            && ($run['head_branch'] ?? null) === $channel
            && preg_match('/^[a-f0-9]{40}$/D', $source['head_sha'] ?? '')
            && ($run['head_sha'] ?? null) === $source['head_sha']
            && ($run['repository']['id'] ?? null) === $source['repository_id']
            && ($run['head_repository']['id'] ?? null) === $source['repository_id']
            && strcasecmp($run['repository']['full_name'] ?? '', $repo) === 0
            && strcasecmp($run['head_repository']['full_name'] ?? '', $repo) === 0
            && in_array($run['path'] ?? null, [self::WORKFLOW, self::WORKFLOW.'@'.$channel], true)
            && in_array($run['event'] ?? null, ['push', 'workflow_dispatch'], true)
            && ($run['status'] ?? null) === 'completed'
            && ($run['conclusion'] ?? null) === 'success';
    }

    private function transfer(PendingRequest $api, array $artifact, string $destination): void
    {
        $bytes = $artifact['size_in_bytes'] ?? null;
        $digest = $artifact['digest'] ?? '';
        if (! is_int($artifact['id'] ?? null) || $artifact['id'] < 1
            || ! is_int($bytes) || $bytes < 1 || $bytes > self::MAX_ARCHIVE
            || ! preg_match('/^sha256:[a-f0-9]{64}$/D', $digest)) {
            throw new RuntimeException;
        }

        $redirect = $api->get('artifacts/'.$artifact['id'].'/zip');
        $url = $redirect->header('Location');
        if ($redirect->status() !== 302
            || ! preg_match('~^https://(?:[a-z0-9]{3,24}\.blob\.core\.windows\.net|results-receiver\.actions\.githubusercontent\.com)/[^\x00-\x20\x7f#\\\\]+$~iD', $url)) {
            throw new RuntimeException;
        }

        $file = @fopen($destination, 'x+b');
        if ($file === false) {
            throw new RuntimeException;
        }
        $verified = false;
        try {
            // Start a fresh request so the storage service never receives GitHub API headers.
            $download = $this->request($bytes, 600)->sink($file)->get($url);

            if (! $download->ok() || ! fflush($file) || fstat($file)['size'] !== $bytes
                || ! hash_equals($digest, 'sha256:'.hash_file('sha256', $destination))) {
                throw new RuntimeException;
            }
            $verified = true;
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
            if (! $verified) {
                @unlink($destination);
            }
        }
    }
}
