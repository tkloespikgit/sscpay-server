<?php

namespace App\Services;

use App\Support\WalletReleaseManifest;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

final class WalletBuildRequest
{
    private function key(string $version): string
    {
        return 'wallet-build:'.hash('sha256', implode('|', [
            config('services.wallet_build.repository'), config('services.wallet_build.commit'),
            config('wallet-release.channel'), $version,
        ]));
    }

    public function status(string $version): ?string
    {
        try {
            return Cache::get($this->key($version));
        } catch (Throwable) {
            return null;
        }
    }

    private function report(string $version, string $state, string $message): string
    {
        Cache::put($this->key($version), $state, now()->addMinutes(30));

        return $message;
    }

    /** Called only after a real sync found missing signatures. Never log HTTP exceptions or response bodies. */
    public function request(string $version): string
    {
        $repo = (string) config('services.wallet_build.repository');
        $token = (string) config('services.wallet_build.token');
        $commit = (string) config('services.wallet_build.commit');
        $channel = (string) config('wallet-release.channel');
        if (blank($token)) {
            return filled(config('services.wallet_build.artifact_token'))
                ? '等待 GitHub 签名包，未启用补建。'
                : '未启用 GitHub 拉取或补建，私有仓库请配置 WALLET_ARTIFACT_TOKEN。';
        }
        if (! preg_match('~^[a-zA-Z0-9-]+/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$~D', $repo)
            || ! preg_match('/^[a-f0-9]{40}$/D', $commit)
            || $channel !== config('services.wallet_build.branch')
            || ! WalletReleaseManifest::validVersion($version, $channel)
            || ($channel === 'dev' && (! in_array(config('app.env'), ['local', 'testing', 'staging'], true)
                || ! str_ends_with($version, '-dev.'.config('wallet-release.tree'))))) {
            return '补建已阻止，请核对仓库、渠道、部署版本和凭据。';
        }

        try {
            $result = Cache::lock($this->key($version).':lock', 60)->get(function () use ($version, $repo, $token, $commit, $channel): string {
                $actions = 'https://api.github.com/repos/'.$repo.'/actions';
                $url = $actions.'/workflows/wallet-release.yml';
                $http = Http::withToken($token)->acceptJson()->withUserAgent('SSCPay-Wallet-Deploy')
                    ->withHeader('X-GitHub-Api-Version', '2026-03-10')
                    ->connectTimeout(3)->timeout(10)->withoutRedirecting();
                $previous = $this->existingRun($http, $actions, $channel, $commit, $version);
                if ($previous !== null) {
                    return $previous;
                }

                // A timeout may still have enqueued a run. The next sync checks runs before considering a retry.
                if (! Cache::add($this->key($version).':sent', true, now()->addHour())) {
                    return $this->report($version, 'waiting', '近期已请求补建，等待结果。');
                }
                $dispatch = $http->post($url.'/dispatches', [
                    'ref' => $channel,
                    'inputs' => ['expected_commit' => $commit, 'expected_release' => $version],
                ]);
                if (! $dispatch->successful()) {
                    if ($dispatch->clientError()) {
                        Cache::forget($this->key($version).':sent');
                    }

                    return $this->report($version, 'failed', 'GitHub 未接受补建请求，请检查 Actions 写权限及默认分支上的工作流。');
                }

                $runId = $dispatch->json('workflow_run_id');
                if (is_int($runId) && $runId > 0) {
                    Cache::put($this->key($version).':run', $runId, now()->addDays(30));
                }

                return $this->report($version, 'building', '已请求 GitHub 构建该提交，定时任务将自动同步。');
            });

            return $result === false ? '其他节点正在检查补建。' : $result;
        } catch (Throwable) {
            return '补建状态暂不可用，请检查网络与共享缓存，稍后自动复查。';
        }
    }

    private function existingRun(PendingRequest $http, string $actions, string $channel, string $commit, string $version): ?string
    {
        // A dispatch targets a branch. If its head moved, the run will not appear in a query by deployed SHA.
        $runId = Cache::get($this->key($version).':run');
        if (is_int($runId) && $runId > 0) {
            $response = $http->get($actions.'/runs/'.$runId);
            if (! $response->ok() || $response->json('event') !== 'workflow_dispatch') {
                return $this->report($version, 'failed', '无法核对已请求的补建，请检查 GitHub Actions。');
            }
            if ($response->json('head_branch') !== $channel || $response->json('head_sha') !== $commit) {
                return $this->report($version, 'failed', '远端分支与部署提交不一致，请先部署最新提交。');
            }
            $runs = [$response->json()];
        } else {
            $response = $http->get($actions.'/workflows/wallet-release.yml/runs', ['branch' => $channel, 'head_sha' => $commit, 'per_page' => 30]);
            $runs = $response->json('workflow_runs');
            if (! $response->ok() || ! is_array($runs) || ! array_is_list($runs)) {
                return $this->report($version, 'failed', '无法查询 GitHub 发布记录，请检查仓库、工作流与令牌。');
            }
        }

        foreach ($runs as $run) {
            if (($run['head_branch'] ?? null) !== $channel || ($run['head_sha'] ?? null) !== $commit
                || ! in_array($run['event'] ?? null, ['push', 'workflow_dispatch'], true)) {
                continue;
            }
            if (($run['status'] ?? null) !== 'completed') {
                return $this->report($version, 'building', '当前分支已有构建排队或运行中。');
            }
            if ($run['event'] === 'workflow_dispatch') {
                return ($run['conclusion'] ?? null) === 'success'
                    ? $this->report($version, 'waiting', '补建已完成，请核对签名包与同步进度。')
                    : $this->report($version, 'failed', '该提交补建未成功，请检查 GitHub Actions 后重试原任务。');
            }
            // A successful push may have skipped publish because the numeric version was unchanged.
            if (in_array($run['conclusion'] ?? null, ['success', 'failure'], true)) {
                $id = $run['id'] ?? null;
                if (! is_int($id) || $id < 1) {
                    return $this->report($version, 'failed', '无法确认 GitHub 发布任务。');
                }
                $jobs = $http->get($actions.'/runs/'.$id.'/jobs');
                $published = collect($jobs->json('jobs'))->firstWhere('name', 'publish');
                if (! $jobs->ok() || ! isset($published['conclusion'])) {
                    return $this->report($version, 'failed', '无法核对发布步骤，请检查 GitHub Actions。');
                }
                if ($published['conclusion'] !== 'skipped') {
                    return $this->report($version, 'failed', $published['conclusion'] === 'success'
                        ? 'GitHub 构建已完成，请核对制品保留期及服务器读取权限。'
                        : '发布步骤曾中断，请重试原发布任务，避免覆盖同版文件。');
                }
            }
        }

        return null;
    }
}
