<?php

namespace App\Services\PlatformMonitoring;

use App\Jobs\PlatformQueueProbe;
use App\Jobs\SendOrderNotificationJob;
use Generator;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class QueueReadings
{
    public const WARNING_WAIT_SECONDS = 300;

    public const CRITICAL_WAIT_SECONDS = 900;

    public static function probeTimeout(string $queue): int
    {
        return max(180, (int) config('platform-monitoring.worker_timeouts.'.$queue) + 60);
    }

    public const SAMPLE_LIMIT = 200;

    public function __construct(private readonly MonitorStore $store) {}

    public function collect(): void
    {
        foreach (MonitorCatalog::QUEUES as $queue => $jobs) {
            try {
                $connection = Queue::connection();
                $rows = $this->queueRows($connection, $queue);
                $snapshot = $this->snapshot($rows, $jobs);
                foreach ($snapshot as $job => $details) {
                    $this->store->observe('queue:'.$queue.':'.$job, $this->level($queue, $details), $details);
                }
                $this->probe($queue, $connection->getConnectionName());
            } catch (Throwable) {
                $this->store->observe('worker:'.$queue, 'critical', ['stage' => 'queue-data-unavailable']);
                foreach ($jobs as $job) {
                    $this->store->observe('queue:'.$queue.':'.$job, 'unknown');
                }
            }
        }
    }

    /** @return array{sampled: bool, tasks: list<array{attemptId: ?int, stage: string, since: int}>} */
    public function notificationTasks(): array
    {
        $sample = $this->queueRows(Queue::connection(), 'notifications');
        $tasks = [];
        foreach ($this->observedJobs($sample['rows'], [class_basename(SendOrderNotificationJob::class)]) as [$row, , $stage, $since]) {
            $tasks[] = ['attemptId' => $this->notificationAttemptId($row), 'stage' => $stage, 'since' => $since];
        }

        return ['sampled' => $sample['sampled'], 'tasks' => $tasks];
    }

    private function queueRows(mixed $connection, string $queue): array
    {
        return match (true) {
            $connection instanceof RedisQueue => $this->redisRows($connection, $queue),
            $connection instanceof DatabaseQueue => $this->databaseRows($connection, $queue),
            default => throw new \RuntimeException('Unsupported queue connection for monitoring.'),
        };
    }

    private function notificationAttemptId(array $row): ?int
    {
        $class = SendOrderNotificationJob::class;
        $command = $row['data']['command'] ?? null;
        $prefix = 'O:'.strlen($class).':"'.$class.'":';
        if (($row['data']['commandName'] ?? null) !== $class || ! is_string($command) || ! str_starts_with($command, $prefix)) {
            return null;
        }

        // Read the leading scalar identifier from Laravel's job payload without instantiating the job.
        $properties = substr($command, strlen($prefix), 128);
        if (! preg_match('/\A[0-9]+:\{(?:s:5:"tries";i:[0-9]+;)?s:9:"attemptId";i:([1-9][0-9]*);/', $properties, $matches)) {
            return null;
        }

        $id = filter_var($matches[1], FILTER_VALIDATE_INT);

        return $id === false ? null : $id;
    }

    private function probe(string $queue, string $connection): void
    {
        $now = now()->timestamp;
        Cache::add('platform-monitor:worker-start:'.$queue, $now, now()->addDay());
        $lastSeen = Cache::get('platform-monitor:worker:'.$queue);
        $age = $now - (int) ($lastSeen ?? Cache::get('platform-monitor:worker-start:'.$queue, $now));
        $level = $age >= self::probeTimeout($queue) ? 'critical' : ($lastSeen === null ? 'unknown' : 'healthy');
        if (Cache::add('platform-monitor:probe:'.$queue, 1, 55)) {
            PlatformQueueProbe::dispatch($queue)->onConnection($connection)->onQueue($queue);
        }

        $this->store->observe('worker:'.$queue, $level, [
            'seconds' => $age, 'has_consumed' => $lastSeen !== null,
            'stage' => $level === 'critical' ? 'queue-probe-timeout' : 'queue-probe-active',
        ]);
    }

    private function redisRows(RedisQueue $queue, string $name): array
    {
        $redis = $queue->getConnection();
        $key = $queue->getQueue($name);
        $now = now()->timestamp;
        $retryAfter = (int) config('queue.connections.'.$queue->getConnectionName().'.retry_after');
        $limit = ['withscores' => true, 'limit' => [0, self::SAMPLE_LIMIT]];
        $ready = $redis->lrange($key, 0, self::SAMPLE_LIMIT - 1);
        $running = $redis->zrangebyscore($key.':reserved', '('.$now, '+inf', $limit);
        $expired = $redis->zrangebyscore($key.':reserved', '-inf', (string) $now, $limit);
        $delayed = $redis->zrangebyscore($key.':delayed', '-inf', (string) $now, $limit);

        return [
            'sampled' => max(count($ready), count($running), count($expired), count($delayed)) >= self::SAMPLE_LIMIT,
            'rows' => [
                ...array_map(fn ($payload) => [$payload, 'waiting', null], $ready),
                ...array_map(fn ($payload, $score) => [$payload, 'running', (int) $score - $retryAfter], array_keys($running), $running),
                ...array_map(fn ($payload, $score) => [$payload, 'retry', (int) $score], array_keys($expired), $expired),
                ...array_map(fn ($payload, $score) => [$payload, 'waiting', (int) $score], array_keys($delayed), $delayed),
            ],
        ];
    }

    private function databaseRows(DatabaseQueue $queue, string $name): array
    {
        $now = now()->timestamp;
        $config = config('queue.connections.'.$queue->getConnectionName());
        $expired = $now - (int) $config['retry_after'];
        $base = $queue->getDatabase()->table($config['table'])->where('queue', $name);
        $ready = (clone $base)->whereNull('reserved_at')->where('available_at', '<=', $now)
            ->orderBy('available_at')->limit(self::SAMPLE_LIMIT)->get(['payload', 'attempts', 'available_at']);
        $running = (clone $base)->where('reserved_at', '>', $expired)->orderBy('reserved_at')
            ->limit(self::SAMPLE_LIMIT)->get(['payload', 'reserved_at']);
        $retry = (clone $base)->where('reserved_at', '<=', $expired)->orderBy('reserved_at')
            ->limit(self::SAMPLE_LIMIT)->get(['payload', 'reserved_at']);

        return [
            'sampled' => max($ready->count(), $running->count(), $retry->count()) >= self::SAMPLE_LIMIT,
            'rows' => [
                ...$ready->map(fn ($row) => [$row->payload, $row->attempts > 0 ? 'retry' : 'waiting', (int) $row->available_at])->all(),
                ...$running->map(fn ($row) => [$row->payload, 'running', (int) $row->reserved_at])->all(),
                ...$retry->map(fn ($row) => [$row->payload, 'retry', (int) $row->reserved_at + (int) $config['retry_after']])->all(),
            ],
        ];
    }

    private function snapshot(array $sample, array $allowed): array
    {
        $now = now()->timestamp;
        $stats = array_fill_keys($allowed, [
            'count' => 0, 'seconds' => 0, 'stage' => 'waiting', 'sampled' => $sample['sampled'],
            'waiting' => 0, 'running' => 0, 'retry' => 0, 'wait_seconds' => 0, 'run_seconds' => 0,
        ]);
        foreach ($this->observedJobs($sample['rows'], $allowed, $now) as [, $job, $stage, $since]) {
            $age = max(0, $now - $since);
            $stats[$job][$stage]++;
            $stats[$job]['count']++;
            $duration = $stage === 'running' ? 'run_seconds' : 'wait_seconds';
            $stats[$job][$duration] = max($stats[$job][$duration], $age);
            if ($age >= $stats[$job]['seconds']) {
                $stats[$job]['seconds'] = $age;
                $stats[$job]['stage'] = $stage;
            }
        }

        return $stats;
    }

    private function observedJobs(array $rows, array $allowed, ?int $now = null): Generator
    {
        $now ??= now()->timestamp;
        $allowed = array_fill_keys($allowed, true);
        $seen = [];

        foreach ($rows as [$payload, $stage, $since]) {
            $row = json_decode($payload, true, depth: 32);
            $job = class_basename((string) ($row['displayName'] ?? ''));
            $id = $row['uuid'] ?? null;
            if (! isset($allowed[$job]) || ! is_string($id) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if ($stage === 'waiting' && ($row['attempts'] ?? 0) > 0) {
                $stage = 'retry';
            }

            yield [$row, $job, $stage, $since ?? (int) ($row['createdAt'] ?? $now)];
        }
    }

    private function level(string $queue, array $details): string
    {
        $timeout = (int) config('platform-monitoring.worker_timeouts.'.$queue);

        return match (true) {
            $details['wait_seconds'] >= self::CRITICAL_WAIT_SECONDS || $details['run_seconds'] > $timeout => 'critical',
            $details['wait_seconds'] >= self::WARNING_WAIT_SECONDS => 'warning',
            $details['sampled'] => 'unknown',
            default => 'healthy',
        };
    }
}
