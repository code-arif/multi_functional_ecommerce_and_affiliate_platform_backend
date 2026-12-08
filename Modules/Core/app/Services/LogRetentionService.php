<?php

namespace Modules\Core\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * P7 — log retention.
 *
 * Laravel's `daily` channels already rotate by date but never delete, so the
 * media disk grows without bound and the oldest evidence a compliance review
 * needs sits next to gigabytes nobody reads. This service applies each
 * channel's configured retention (`days` in `config/logging.php`) to the files
 * the channel has actually written, and is safe to run on a schedule: a file is
 * chosen purely by the date in its name, so a second run deletes nothing.
 */
class LogRetentionService
{
    /**
     * @return array<string, array{driver: string|null, retention: int|null, deleted: int, kept: int, bytes: int, failed: array<int, string>, skipped: string|null}>
     */
    public function prune(
        ?string $onlyChannel = null,
        ?int $days = null,
        bool $dryRun = false,
        ?CarbonInterface $now = null,
    ): array {
        $now ??= now();
        $results = [];

        foreach ((array) config('logging.channels', []) as $name => $channel) {
            if ($onlyChannel !== null && $name !== $onlyChannel) {
                continue;
            }

            $results[$name] = $this->pruneChannel((string) $name, (array) $channel, $days, $dryRun, $now);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $channel
     * @return array{driver: string|null, retention: int|null, deleted: int, kept: int, bytes: int, failed: array<int, string>, skipped: string|null}
     */
    private function pruneChannel(string $name, array $channel, ?int $days, bool $dryRun, CarbonInterface $now): array
    {
        $result = [
            'driver' => $channel['driver'] ?? null,
            'retention' => null,
            'deleted' => 0,
            'kept' => 0,
            'bytes' => 0,
            'failed' => [],
            'skipped' => null,
        ];

        $path = $channel['path'] ?? null;

        if (! is_string($path) || $path === '') {
            $result['skipped'] = 'no file path';

            return $result;
        }

        // Only the file drivers write one file per day. stderr/syslog/null never
        // keep history locally, so there is nothing to prune.
        if (! in_array($channel['driver'] ?? null, ['daily', 'single'], true)) {
            $result['skipped'] = 'not a file channel';

            return $result;
        }

        $retention = max(1, $days ?? (int) ($channel['days'] ?? config('ecommerce.logs.default_retention_days', 14)));
        $result['retention'] = $retention;

        if (($channel['driver'] ?? null) === 'single') {
            // A single channel has no rotation: replacing it would lose the log
            // someone may be reading right now. Switch it to `daily` to prune.
            $result['skipped'] = 'single file channel (not rotated)';

            return $result;
        }

        $directory = dirname($path);
        $base = basename($path, '.log');

        $files = glob($directory . DIRECTORY_SEPARATOR . $base . '-*.log') ?: [];

        // Cutoff is the start of the first day that must survive: with 14 days of
        // retention and a run on the 20th, files dated the 7th and later stay.
        $cutoff = Carbon::instance($now->toDateTime())->startOfDay()->subDays($retention);

        foreach ($files as $file) {
            if (! preg_match('/-(\d{4}-\d{2}-\d{2})\.log$/', $file, $matches)) {
                continue;
            }

            try {
                $written = Carbon::createFromFormat('Y-m-d', $matches[1])->startOfDay();
            } catch (\Throwable) {
                // An unexpected name is left alone rather than guessed at.
                continue;
            }

            if ($written->greaterThanOrEqualTo($cutoff)) {
                $result['kept']++;

                continue;
            }

            // The active file is never a candidate, whatever its name says.
            if (realpath($file) === realpath($path)) {
                $result['kept']++;

                continue;
            }

            $size = @filesize($file) ?: 0;

            if ($dryRun) {
                $result['deleted']++;
                $result['bytes'] += (int) $size;

                continue;
            }

            if (@unlink($file)) {
                $result['deleted']++;
                $result['bytes'] += (int) $size;
            } else {
                $result['failed'][] = $file;
            }
        }

        return $result;
    }
}
