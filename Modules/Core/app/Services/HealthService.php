<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Search\Services\ElasticsearchService;
use Throwable;

/**
 * P7 — is this instance actually able to serve traffic?
 *
 * Every check performs a real round trip against the dependency instead of
 * inspecting config, so a green readiness response means the database answered,
 * the cache read back what it wrote, the queue is reachable and the media disk
 * accepts writes. Search is reported but never fails readiness: the SQL driver
 * is a supported degraded mode, not an outage.
 */
class HealthService
{
    /**
     * @return array<string, array{ok: bool, message: string, ms: float}>
     */
    public function checks(): array
    {
        return [
            'database' => $this->probe(fn () => DB::select('select 1')),
            'cache' => $this->probe(function () {
                $key = 'health:probe:'.Str::random(10);

                Cache::put($key, 'ok', 10);
                $value = Cache::get($key);
                Cache::forget($key);

                if ($value !== 'ok') {
                    throw new \RuntimeException('cache did not return the value it stored');
                }
            }),
            'queue' => $this->queueProbe(),
            'storage' => $this->probe(function () {
                $disk = Storage::disk(config('filesystems.default'));
                $path = 'health/probe-'.Str::random(10).'.txt';

                $disk->put($path, 'ok');
                $value = $disk->get($path);
                $disk->delete($path);

                if ($value !== 'ok') {
                    throw new \RuntimeException('media disk did not return the file it stored');
                }
            }),
            'search' => $this->searchReport(),
        ];
    }

    /**
     * @return array{ok: bool, checked_at: string, checks: array<string, array{ok: bool, message: string, ms: float}>}
     */
    public function ready(): array
    {
        $checks = $this->checks();

        return [
            'ok' => collect($checks)->every(fn (array $check) => $check['ok']),
            'checked_at' => now()->toIso8601String(),
            'checks' => $checks,
        ];
    }

    /**
     * @return array{ok: bool, message: string, ms: float}
     */
    private function probe(callable $check): array
    {
        $started = microtime(true);

        try {
            $check();

            return [
                'ok' => true,
                'message' => 'ok',
                'ms' => round((microtime(true) - $started) * 1000, 2),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'ms' => round((microtime(true) - $started) * 1000, 2),
            ];
        }
    }

    /**
     * @return array{ok: bool, message: string, ms: float}
     */
    private function queueProbe(): array
    {
        $driver = config('queue.default');

        // The sync driver runs jobs inline; it has no backlog to measure and
        // nothing can be down, so it is healthy by definition.
        if ($driver === 'sync') {
            return ['ok' => true, 'message' => 'sync driver (jobs run inline)', 'ms' => 0.0];
        }

        $started = microtime(true);

        try {
            $size = Queue::size();

            return [
                'ok' => true,
                'message' => "{$driver} reachable, {$size} job(s) waiting",
                'ms' => round((microtime(true) - $started) * 1000, 2),
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'message' => $e->getMessage(),
                'ms' => round((microtime(true) - $started) * 1000, 2),
            ];
        }
    }

    /**
     * Search degradation is reported, never fatal.
     *
     * @return array{ok: bool, message: string, ms: float}
     */
    private function searchReport(): array
    {
        $driver = (string) config('search.driver', 'database');

        if ($driver !== 'elasticsearch') {
            return ['ok' => true, 'message' => 'database driver (SQL fallback)', 'ms' => 0.0];
        }

        $available = app(ElasticsearchService::class)->isAvailable();

        return [
            'ok' => true,
            'message' => $available ? 'elasticsearch reachable' : 'DEGRADED: elasticsearch unavailable, SQL fallback active',
            'ms' => 0.0,
        ];
    }
}
