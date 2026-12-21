<?php

namespace Tests\Feature;

use App\Services\WalletArtifactDownload;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class WalletArtifactDownloadTest extends TestCase
{
    private const API = 'https://api.github.com/repos/example/pay/actions';

    private const BLOB = 'https://result123.blob.core.windows.net/build/archive?sig=private-url';

    private string $destination;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.wallet_build.repository' => 'example/pay',
            'services.wallet_build.artifact_token' => 'read-token',
            'services.wallet_build.token' => 'dispatch-token',
        ]);
        $directory = sys_get_temp_dir().'/wallet-artifact-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $this->destination = $directory.'/artifact.zip';
    }

    protected function tearDown(): void
    {
        if (is_file($this->destination)) {
            unlink($this->destination);
        }
        rmdir(dirname($this->destination));
        parent::tearDown();
    }

    private function artifact(string $version = '1.2.3', string $channel = 'main'): array
    {
        return [
            'id' => 10, 'name' => 'sscpay-wallet-signed-'.$version, 'expired' => false,
            'size_in_bytes' => 3, 'digest' => 'sha256:'.hash('sha256', 'zip'),
            'archive_download_url' => 'https://untrusted.invalid/zip',
            'workflow_run' => [
                'id' => 25, 'head_branch' => $channel, 'head_sha' => str_repeat('a', 40),
                'repository_id' => 7, 'head_repository_id' => 7,
            ],
        ];
    }

    private function runDetails(): array
    {
        return [
            'id' => 25, 'head_branch' => 'main', 'head_sha' => str_repeat('a', 40),
            'path' => '.github/workflows/wallet-release.yml', 'event' => 'push',
            'status' => 'completed', 'conclusion' => 'success',
            'repository' => ['id' => 7, 'full_name' => 'example/pay'],
            'head_repository' => ['id' => 7, 'full_name' => 'example/pay'],
        ];
    }

    private function download(string $version = '1.2.3', string $channel = 'main'): bool
    {
        return app(WalletArtifactDownload::class)->download($version, $channel, $this->destination);
    }

    private function fakeArchive(array $responses = []): void
    {
        Http::fake($responses + [
            self::API.'/artifacts?*' => Http::response(['artifacts' => [$this->artifact()]]),
            self::API.'/runs/25' => Http::response($this->runDetails()),
            self::API.'/artifacts/10/zip' => Http::response('', 302, ['Location' => self::BLOB]),
            self::BLOB => Http::response('zip'),
            '*' => Http::response('', 400),
        ]);
    }

    #[TestWith(['main', 'read-token'])]
    #[TestWith(['dev', 'dispatch-token'])]
    public function test_downloads_the_exact_signed_release_without_forwarding_credentials(string $channel, string $token): void
    {
        $version = '1.2.3';
        $run = $this->runDetails();
        if ($channel === 'dev') {
            config(['services.wallet_build.artifact_token' => '']);
            $version .= '-dev.'.str_repeat('b', 40);
            $run['event'] = 'workflow_dispatch';
            $run['head_branch'] = 'dev';
            $run['path'] .= '@dev';
        }
        $artifact = $this->artifact($version, $channel);
        Http::fake([
            self::API.'/artifacts?name='.$artifact['name'].'*' => Http::response(['artifacts' => [$artifact]]),
            self::API.'/runs/25' => Http::response($run),
            self::API.'/artifacts/10/zip' => Http::response('', 302, ['Location' => self::BLOB]),
            self::BLOB => Http::response('zip'),
        ]);

        $this->assertTrue($this->download($version, $channel));
        $this->assertFileExists($this->destination);
        $this->assertSame('zip', file_get_contents($this->destination));
        Http::assertSentCount(4);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET'
            || ($request->url() === self::BLOB
                ? $request->hasHeader('Authorization') || $request->hasHeader('X-GitHub-Api-Version')
                : ! $request->hasHeader('Authorization', 'Bearer '.$token)));
    }

    public function test_missing_expired_cross_channel_and_fork_artifacts_are_skipped(): void
    {
        $artifact = $this->artifact();
        $fork = $artifact;
        $fork['workflow_run']['head_repository_id'] = 8;
        Http::fake([self::API.'/artifacts?*' => Http::response(['artifacts' => [
            $this->artifact('1.2.4'), $this->artifact('1.2.3', 'dev'), ['expired' => true] + $artifact, $fork,
        ]])]);

        $this->assertFalse($this->download());
        $this->assertFileDoesNotExist($this->destination);
        Http::assertSentCount(1);
    }

    #[TestWith(['status', 'in_progress'])]
    #[TestWith(['conclusion', 'failure'])]
    #[TestWith(['event', 'pull_request'])]
    #[TestWith(['path', '.github/workflows/other.yml'])]
    #[TestWith(['path', '.github/workflows/wallet-release.yml@dev'])]
    #[TestWith(['head_branch', 'dev'])]
    #[TestWith(['head_sha', 'other-sha'])]
    #[TestWith(['head_repository.id', 8])]
    #[TestWith(['repository.full_name', 'other/pay'])]
    public function test_untrusted_or_unfinished_runs_cannot_supply_an_archive(string $key, int|string $value): void
    {
        $run = $this->runDetails();
        data_set($run, $key, $value);
        $this->fakeArchive([self::API.'/runs/25' => Http::response($run)]);

        $this->assertFalse($this->download());
        Http::assertSentCount(2);
    }

    #[TestWith(['http://result123.blob.core.windows.net/build'])]
    #[TestWith(['https://result123.blob.core.windows.net.evil.invalid/build'])]
    #[TestWith(['https://result123.blob.core.windows.net@untrusted.invalid/build'])]
    #[TestWith(['https://result123.blob.core.windows.net:8080/build'])]
    #[TestWith(['https://127.0.0.1/build'])]
    public function test_only_the_expected_https_blob_host_is_contacted(string $location): void
    {
        $this->fakeArchive([
            self::API.'/artifacts/10/zip' => Http::response('', 302, ['Location' => $location]),
        ]);

        $this->assertSafeFailure();
        Http::assertSentCount(3);
    }

    #[TestWith([403, 'private-response'])]
    #[TestWith([302, ''])]
    #[TestWith([200, 'bad'])]
    #[TestWith([200, 'zip-extra'])]
    public function test_invalid_archives_and_further_redirects_are_deleted(int $status, string $body): void
    {
        $this->fakeArchive([
            self::BLOB => Http::response($body, $status, ['Location' => 'https://untrusted.invalid/']),
        ]);

        $this->assertSafeFailure();
        Http::assertSentCount(4);
    }

    #[TestWith(['digest', ''])]
    #[TestWith(['size_in_bytes', 4_294_967_296])]
    public function test_unverifiable_or_oversized_files_are_rejected_before_downloading(string $key, int|string $value): void
    {
        $this->fakeArchive([
            self::API.'/artifacts?*' => Http::response(['artifacts' => [[$key => $value] + $this->artifact()]]),
        ]);

        $this->assertSafeFailure();
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/zip'));
    }

    public function test_github_denial_does_not_expose_credentials_or_response(): void
    {
        Http::fake([self::API.'/artifacts?*' => Http::response('private-response', 403)]);

        $this->assertSafeFailure();
        Http::assertSentCount(1);
    }

    public function test_network_failure_removes_the_partial_file_without_leaking_the_signed_url(): void
    {
        $this->fakeArchive([self::BLOB => Http::failedConnection('read-token '.self::BLOB)]);

        $this->assertSafeFailure();
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/zip'));
    }

    #[TestWith(['example/pay/../other', 'read-token'])]
    #[TestWith(['example/pay', ''])]
    public function test_invalid_configuration_never_sends_credentials(string $repository, string $token): void
    {
        config([
            'services.wallet_build.repository' => $repository,
            'services.wallet_build.artifact_token' => $token,
            'services.wallet_build.token' => '',
        ]);
        Http::fake();

        $this->assertSafeFailure();
        Http::assertNothingSent();
    }

    public function test_existing_destination_is_never_overwritten_or_removed(): void
    {
        file_put_contents($this->destination, 'existing');
        $this->fakeArchive();

        try {
            $this->download();
            $this->fail('Expected the existing destination to be protected.');
        } catch (RuntimeException) {
            $this->assertSame('existing', file_get_contents($this->destination));
            Http::assertNotSent(fn (Request $request): bool => $request->url() === self::BLOB);
        }
    }

    private function assertSafeFailure(): void
    {
        try {
            $this->download();
            $this->fail('Expected the artifact download to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('token', $exception->getMessage());
            $this->assertStringNotContainsString('private-', $exception->getMessage());
            $this->assertStringNotContainsString('https://', $exception->getMessage());
            $this->assertFileDoesNotExist($this->destination);
        }
    }
}
