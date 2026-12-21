<?php

namespace Tests\Feature;

use App\Services\WalletBuildRequest;
use App\Services\WalletReleaseService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class WalletBuildRequestTest extends TestCase
{
    private const WORKFLOW = 'https://api.github.com/repos/example/pay/actions/workflows/wallet-release.yml';

    private function configure(string $channel = 'dev'): string
    {
        config([
            'services.wallet_build.repository' => 'example/pay',
            'services.wallet_build.token' => 'mock-dispatch-token',
            'services.wallet_build.commit' => str_repeat('a', 40),
            'services.wallet_build.branch' => $channel,
            'wallet-release.channel' => $channel,
            'wallet-release.tree' => str_repeat('b', 40),
        ]);

        return $channel === 'dev' ? '0.9.1-dev.'.str_repeat('b', 40) : '0.9.1';
    }

    public function test_an_artifact_read_token_is_never_used_to_request_a_build(): void
    {
        $version = $this->configure();
        config(['services.wallet_build.token' => null, 'services.wallet_build.artifact_token' => 'read-only']);
        Http::fake();

        $this->assertStringContainsString('未启用补建', app(WalletBuildRequest::class)->request($version));
        Http::assertNothingSent();
    }

    #[TestWith(['main'])]
    #[TestWith(['dev'])]
    public function test_only_real_pending_sync_dispatches_the_exact_deployed_build_once(string $channel): void
    {
        $version = $this->configure($channel);
        Http::preventStrayRequests();
        Http::fake([
            self::WORKFLOW.'/runs*' => Http::response(['workflow_runs' => []]),
            self::WORKFLOW.'/dispatches' => Http::response('', 204),
        ]);
        $this->mock(WalletReleaseService::class)->shouldReceive('sync')->times(3)
            ->andReturn(['version' => $version, 'status' => 'pending']);

        $this->artisan('wallet:sync --dry-run')->assertSuccessful();
        Http::assertNothingSent();
        $this->artisan('wallet:sync')->assertSuccessful()->expectsOutputToContain('已请求 GitHub');
        $this->assertSame('building', app(WalletBuildRequest::class)->status($version));
        $this->artisan('wallet:sync')->assertSuccessful()->expectsOutputToContain('近期已请求补建');

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::WORKFLOW.'/dispatches'
            && $request->hasHeader('Authorization', 'Bearer mock-dispatch-token')
            && $request->data() === [
                'ref' => $channel,
                'inputs' => ['expected_commit' => str_repeat('a', 40), 'expected_release' => $version],
            ]);
    }

    #[TestWith(['in_progress', null, 'building'])]
    #[TestWith(['completed', 'failure', 'failed'])]
    #[TestWith(['completed', 'success', 'waiting'])]
    public function test_an_existing_dispatch_is_not_repeated(string $status, ?string $conclusion, string $expected): void
    {
        $version = $this->configure();
        Http::fake([self::WORKFLOW.'/runs*' => Http::response(['workflow_runs' => [[
            'event' => 'workflow_dispatch', 'head_branch' => 'dev', 'head_sha' => str_repeat('a', 40),
            'status' => $status, 'conclusion' => $conclusion,
        ]]])]);
        $build = app(WalletBuildRequest::class);
        $build->request($version);

        $this->assertSame($expected, $build->status($version));
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
    }

    #[TestWith(['success', 'failed', 2])]
    #[TestWith(['failure', 'failed', 2])]
    #[TestWith(['skipped', 'building', 3])]
    public function test_missing_files_trigger_a_rebuild_only_when_publish_did_not_start(string $publish, string $state, int $requests): void
    {
        $version = $this->configure('main');
        Http::preventStrayRequests();
        Http::fake([
            self::WORKFLOW.'/runs*' => Http::response(['workflow_runs' => [
                ['head_sha' => str_repeat('c', 40), 'head_branch' => 'main', 'status' => 'waiting', 'event' => 'push'],
                ['id' => 18, 'head_sha' => str_repeat('a', 40), 'head_branch' => 'main', 'event' => 'push',
                    'status' => 'completed', 'conclusion' => $publish === 'failure' ? 'failure' : 'success'],
            ]]),
            'https://api.github.com/repos/example/pay/actions/runs/18/jobs' => Http::response([
                'jobs' => [['name' => 'publish', 'conclusion' => $publish]],
            ]),
            self::WORKFLOW.'/dispatches' => Http::response(['workflow_run_id' => 19]),
        ]);
        $build = app(WalletBuildRequest::class);
        $build->request($version);

        $this->assertSame($state, $build->status($version));
        Http::assertSentCount($requests);
    }

    public function test_a_dispatch_that_raced_a_branch_update_is_not_repeated_after_the_cooldown(): void
    {
        $version = $this->configure();
        Http::preventStrayRequests();
        Http::fake([
            self::WORKFLOW.'/runs*' => Http::response(['workflow_runs' => []]),
            self::WORKFLOW.'/dispatches' => Http::response(['workflow_run_id' => 25, 'run_url' => 'https://untrusted.invalid/']),
            'https://api.github.com/repos/example/pay/actions/runs/25' => Http::response([
                'head_branch' => 'dev', 'event' => 'workflow_dispatch', 'head_sha' => str_repeat('d', 40),
                'status' => 'completed', 'conclusion' => 'failure',
            ]),
        ]);
        $build = app(WalletBuildRequest::class);
        $build->request($version);
        $this->travel(2)->hours();
        $this->assertStringContainsString('远端分支与部署提交不一致', $build->request($version));
        $this->assertSame('failed', $build->status($version));
        Http::assertSentCount(3);
    }

    public function test_an_explicit_denial_can_be_retried_after_correcting_permissions(): void
    {
        $version = $this->configure();
        Http::preventStrayRequests();
        Http::fake([
            self::WORKFLOW.'/runs*' => Http::response(['workflow_runs' => []]),
            self::WORKFLOW.'/dispatches' => Http::sequence()->pushStatus(403)->pushStatus(204),
        ]);
        $build = app(WalletBuildRequest::class);
        $build->request($version);
        $this->assertSame('failed', $build->status($version));
        $build->request($version);
        $this->assertSame('building', $build->status($version));
        Http::assertSentCount(4);
    }

    public function test_invalid_repository_mismatched_branch_version_or_production_dev_never_sends_credentials(): void
    {
        Http::fake();
        $build = app(WalletBuildRequest::class);
        $version = $this->configure();
        $build->request('0.9.1');
        $build->request('0.9.1-dev.'.str_repeat('c', 40));
        config(['app.env' => 'production']);
        $build->request($version);
        $version = $this->configure('main');
        config(['services.wallet_build.branch' => 'dev']);
        $build->request($version);
        config(['services.wallet_build.branch' => 'main', 'services.wallet_build.repository' => 'owner/repo/../redirect']);
        $build->request($version);
        Http::assertNothingSent();
    }

    public function test_a_redirect_cannot_forward_the_token_or_leak_the_response(): void
    {
        $version = $this->configure();
        Http::preventStrayRequests();
        Http::fake([self::WORKFLOW.'/runs*' => Http::response('sensitive', 302, ['Location' => 'https://untrusted.invalid/'])]);
        $build = app(WalletBuildRequest::class);
        $message = $build->request($version);

        $this->assertSame('failed', $build->status($version));
        $this->assertStringNotContainsString('sensitive', $message);
        $this->assertStringNotContainsString('mock-dispatch-token', $message);
        Http::assertSentCount(1);
    }
}
