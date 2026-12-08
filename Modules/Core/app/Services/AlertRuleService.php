<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Modules\Orders\Enums\OrderStatus;
use Modules\Orders\Models\Order;
use Modules\Payments\Models\Payment;
use Modules\Payments\Models\Refund;
use Throwable;

/**
 * P7 — the alert rules behind `alerts:check`.
 *
 * Each rule measures one number from the running application (never from
 * config) and compares it with the thresholds in `ecommerce.alerts.rules`:
 * `warning` is reported, `critical` makes the command exit 1 so a cron
 * supervisor or uptime monitor can page on it. A rule that cannot be measured
 * is reported as `unknown` rather than green, because a monitoring blind spot
 * must not look like health.
 */
class AlertRuleService
{
    public const OK = 'ok';

    public const WARNING = 'warning';

    public const CRITICAL = 'critical';

    public const UNKNOWN = 'unknown';

    private const NOTIFIED_KEY = 'alerts:notified:';

    public function __construct(private HealthService $health, private BackupService $backups)
    {
    }

    public function enabled(): bool
    {
        return (bool) config('ecommerce.alerts.enabled', true);
    }

    /**
     * @return array{checked_at: string, status: string, rules: array<string, array<string, mixed>>, firing: string[], notify_to: ?string}
     */
    public function evaluate(): array
    {
        $rules = (array) config('ecommerce.alerts.rules', []);
        $measured = $this->measure(array_keys($rules));

        $results = [];

        foreach ($rules as $key => $rule) {
            $results[$key] = $this->result((string) $key, (array) $rule, $measured[$key]);
        }

        return [
            'checked_at' => now()->toIso8601String(),
            'status' => $this->worst($results),
            'rules' => $results,
            'firing' => array_values(array_map(
                fn (array $rule) => $rule['key'],
                array_filter($results, fn (array $rule) => ! $rule['ok']),
            )),
            'notify_to' => config('ecommerce.alerts.recipient'),
        ];
    }

    /**
     * Rules that are firing and have not been emailed inside the repeat window.
     *
     * @return array<int, array<string, mixed>>
     */
    public function notifiable(array $evaluation): array
    {
        return array_values(array_filter(
            $evaluation['rules'],
            function (array $rule): bool {
                if ($rule['ok']) {
                    return false;
                }

                try {
                    return ! Cache::has(self::NOTIFIED_KEY . $rule['key']);
                } catch (Throwable) {
                    // A broken cache must not silence the alert path.
                    return true;
                }
            },
        ));
    }

    /**
     * @param  string[]  $keys
     */
    public function markNotified(array $keys): void
    {
        $minutes = max(1, (int) config('ecommerce.alerts.repeat_minutes', 240));

        foreach ($keys as $key) {
            try {
                Cache::put(self::NOTIFIED_KEY . $key, now()->toIso8601String(), now()->addMinutes($minutes));
            } catch (Throwable) {
                // Nothing to do: the next run simply reports the rule again.
            }
        }
    }

    /**
     * @param  string[]  $keys
     * @return array<string, array{value: ?float, detail: string}>
     */
    private function measure(array $keys): array
    {
        $readings = [];

        foreach ($keys as $key) {
            try {
                $readings[$key] = $this->probe($key);
            } catch (Throwable $e) {
                $readings[$key] = ['value' => null, 'detail' => 'could not be measured: ' . $e->getMessage()];
            }
        }

        return $readings;
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function probe(string $key): array
    {
        return match ($key) {
            'readiness' => $this->readiness(),
            'queue_backlog' => $this->queueBacklog(),
            'failed_jobs_24h' => $this->failedJobs(),
            'failed_payments_24h' => $this->failedPayments(),
            'sla_breaches_open' => $this->slaBreaches(),
            'refund_rate_7d' => $this->refundRate(),
            'log_disk_mb' => $this->logDiskMb(),
            'backup_age_hours' => $this->backupAge(),
            default => ['value' => null, 'detail' => 'no probe is implemented for this rule'],
        };
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function readiness(): array
    {
        $checks = $this->health->checks();
        $failing = array_keys(array_filter($checks, fn (array $check) => ! $check['ok']));

        return [
            'value' => (float) count($failing),
            'detail' => $failing === []
                ? count($checks) . ' dependency check(s) answered'
                : 'failing: ' . implode(', ', $failing),
        ];
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function queueBacklog(): array
    {
        $driver = (string) config('queue.default');

        // The sync driver runs jobs inline, so there is no backlog to measure.
        if ($driver === 'sync') {
            return ['value' => 0.0, 'detail' => 'sync driver: jobs run inline'];
        }

        return [
            'value' => (float) Queue::size(),
            'detail' => "{$driver} queue",
        ];
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function failedJobs(): array
    {
        if (! Schema::hasTable('failed_jobs')) {
            return ['value' => 0.0, 'detail' => 'no failed_jobs table: nothing can be recorded'];
        }

        // Only the last day: a stale failure already handled by an operator
        // must not keep the rule firing forever.
        $count = DB::table('failed_jobs')
            ->where('failed_at', '>=', now()->subDay())
            ->count();

        return ['value' => (float) $count, 'detail' => 'rows in failed_jobs from the last 24 hours'];
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function failedPayments(): array
    {
        return [
            'value' => (float) Payment::query()
                ->where('payment_status', 'failed')
                ->where('created_at', '>=', now()->subDay())
                ->count(),
            'detail' => 'payments marked failed in the last 24 hours',
        ];
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function slaBreaches(): array
    {
        return [
            'value' => (float) Order::query()
                ->whereNotNull('sla_breached_at')
                ->whereNotIn('status', [
                    OrderStatus::Delivered->value,
                    OrderStatus::Cancelled->value,
                    OrderStatus::Refunded->value,
                    OrderStatus::Returned->value,
                ])
                ->count(),
            'detail' => 'breached orders still open',
        ];
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function refundRate(): array
    {
        $since = now()->subDays(7);

        $paid = Order::query()
            ->whereNotNull('paid_at')
            ->where('paid_at', '>=', $since)
            ->count();

        $refunds = Refund::query()
            ->whereIn('status', ['completed', 'processed', 'succeeded'])
            ->where('created_at', '>=', $since)
            ->count();

        return [
            'value' => $paid > 0 ? round($refunds / $paid * 100, 2) : 0.0,
            'detail' => "{$refunds} refund(s) over {$paid} paid order(s) in 7 days",
        ];
    }

    /**
     * @return array{value: ?float, detail: string}
     */
    private function logDiskMb(): array
    {
        $path = (string) config('ecommerce.alerts.log_path', storage_path('logs'));

        if (! is_dir($path)) {
            return ['value' => 0.0, 'detail' => "no log directory at {$path}"];
        }

        $bytes = 0;
        $files = 0;

        foreach (glob(rtrim($path, '/') . '/*.log') ?: [] as $file) {
            $bytes += (int) @filesize($file);
            $files++;
        }

        return [
            'value' => round($bytes / 1048576, 2),
            'detail' => "{$files} log file(s) in {$path}",
        ];
    }

    /**
     * The age of the newest backup. No manifest at all is `unknown` rather than
     * green: a store whose backups were never written has no evidence to trust.
     *
     * @return array{value: ?float, detail: string}
     */
    private function backupAge(): array
    {
        $freshness = $this->backups->freshness();

        return [
            'value' => $freshness['hours'],
            'detail' => $freshness['detail'],
        ];
    }

    /**
     * @param  array{value: ?float, detail: string}  $reading
     * @return array<string, mixed>
     */
    private function result(string $key, array $rule, array $reading): array
    {
        $level = $this->classify($reading['value'], $rule);
        $label = (string) ($rule['label'] ?? $key);
        $unit = (string) ($rule['unit'] ?? '');
        $suffix = $unit === '' ? '' : ' ' . $unit;

        $limits = collect([
            'warning' => $rule['warning'] ?? null,
            'critical' => $rule['critical'] ?? null,
        ])
            ->filter(fn ($value) => $value !== null)
            ->map(fn ($value, string $name) => "{$name} at {$this->format((float) $value)}")
            ->implode(', ');

        $amount = $this->format($reading['value']);

        $message = match ($level) {
            self::UNKNOWN => "{$label}: not measured ({$reading['detail']})",
            self::OK => "{$label}: {$amount}{$suffix} within limits"
                . ($limits === '' ? '' : " ({$limits})"),
            default => "{$label}: {$amount}{$suffix} is {$level}"
                . ($limits === '' ? '' : " ({$limits})")
                . " — {$reading['detail']}",
        };

        return [
            'key' => $key,
            'label' => $label,
            'unit' => $unit,
            'level' => $level,
            'ok' => $level === self::OK,
            'value' => $reading['value'],
            'warning' => $rule['warning'] ?? null,
            'critical' => $rule['critical'] ?? null,
            'detail' => $reading['detail'],
            'message' => $message,
        ];
    }

    private function classify(?float $value, array $rule): string
    {
        if ($value === null) {
            return self::UNKNOWN;
        }

        $critical = $rule['critical'] ?? null;
        $warning = $rule['warning'] ?? null;

        if ($critical !== null && $value >= (float) $critical) {
            return self::CRITICAL;
        }

        if ($warning !== null && $value >= (float) $warning) {
            return self::WARNING;
        }

        return self::OK;
    }

    /**
     * @param  array<string, array<string, mixed>>  $results
     */
    private function worst(array $results): string
    {
        $levels = array_column($results, 'level');

        foreach ([self::CRITICAL, self::WARNING, self::UNKNOWN] as $level) {
            if (in_array($level, $levels, true)) {
                return $level;
            }
        }

        return self::OK;
    }

    private function format(?float $value): string
    {
        if ($value === null) {
            return 'not measured';
        }

        return fmod($value, 1.0) === 0.0
            ? (string) (int) $value
            : (string) round($value, 2);
    }
}
