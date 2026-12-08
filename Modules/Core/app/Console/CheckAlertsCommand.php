<?php

namespace Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Services\AlertRuleService;
use Throwable;

class CheckAlertsCommand extends Command
{
    protected $signature = 'alerts:check
        {--json : Print the evaluation as JSON for a monitor to parse}
        {--notify : Email the configured recipient about rules firing past their repeat window}';

    protected $description = 'Evaluate the operational alert rules (exit 1 when one is critical).';

    public function handle(AlertRuleService $alerts): int
    {
        if (! $alerts->enabled()) {
            $this->line('Alert rules are disabled (ecommerce.alerts.enabled = false).');

            return self::SUCCESS;
        }

        $evaluation = $alerts->evaluate();

        // A cron entry discards the exit code, so every firing rule also goes
        // to the log: a log-based pager (or the operator reading storage/logs)
        // then sees the alarm even when nobody emails it.
        $this->record($evaluation);

        if ($this->option('json')) {
            $this->line((string) json_encode($evaluation, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->report($evaluation);
        }

        if ($this->option('notify')) {
            $notified = $this->notify($alerts, $evaluation);

            if ($notified === self::FAILURE) {
                return self::FAILURE;
            }
        }

        return $evaluation['status'] === AlertRuleService::CRITICAL
            ? self::FAILURE
            : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $evaluation
     */
    private function record(array $evaluation): void
    {
        foreach ($evaluation['rules'] as $rule) {
            if ($rule['ok']) {
                continue;
            }

            $context = [
                'rule' => $rule['key'],
                'level' => $rule['level'],
                'value' => $rule['value'],
                'warning' => $rule['warning'],
                'critical' => $rule['critical'],
            ];

            if ($rule['level'] === AlertRuleService::CRITICAL) {
                Log::critical('[alerts] ' . $rule['message'], $context);

                continue;
            }

            Log::warning('[alerts] ' . $rule['message'], $context);
        }
    }

    /**
     * @param  array<string, mixed>  $evaluation
     */
    private function report(array $evaluation): void
    {
        foreach ($evaluation['rules'] as $rule) {
            match ($rule['level']) {
                AlertRuleService::CRITICAL => $this->error('[CRITICAL] ' . $rule['message']),
                AlertRuleService::WARNING => $this->warn('[WARNING] ' . $rule['message']),
                AlertRuleService::UNKNOWN => $this->warn('[UNKNOWN] ' . $rule['message']),
                default => $this->line('[ok] ' . $rule['message']),
            };
        }

        $firing = $evaluation['firing'];

        if ($firing === []) {
            $this->info(sprintf('All %d alert rule(s) within limits.', count($evaluation['rules'])));

            return;
        }

        $this->warn(sprintf(
            '%d of %d rule(s) firing: %s.',
            count($firing),
            count($evaluation['rules']),
            implode(', ', $firing),
        ));
    }

    /**
     * @param  array<string, mixed>  $evaluation
     */
    private function notify(AlertRuleService $alerts, array $evaluation): int
    {
        $recipient = $evaluation['notify_to'] ?? null;

        if (in_array($recipient, [null, ''], true)) {
            $this->error('--notify needs ecommerce.alerts.recipient (ALERT_EMAIL) to be set.');

            return self::FAILURE;
        }

        $pending = $alerts->notifiable($evaluation);

        if ($pending === []) {
            $this->line('Nothing to notify: no rule is firing past its repeat window.');

            return self::SUCCESS;
        }

        $count = count($pending);
        $subject = sprintf('[Alerts] %s: %d rule(s) firing', ucfirst((string) $evaluation['status']), $count);

        $lines = array_map(fn (array $rule) => '  - ' . $rule['message'], $pending);

        try {
            Mail::raw(
                implode("\n", array_merge([
                    "Alert check at {$evaluation['checked_at']}",
                    '',
                    "{$count} rule(s) firing:",
                ], $lines, [
                    '',
                    'Run `php artisan alerts:check` for the full report.',
                ])),
                function ($message) use ($recipient, $subject): void {
                    $message->to($recipient)->subject($subject);
                },
            );
        } catch (Throwable $e) {
            // A broken alert path is itself an incident: do not let it pass.
            $this->error('Could not send the alert email: ' . $e->getMessage());

            return self::FAILURE;
        }

        $alerts->markNotified(array_column($pending, 'key'));

        $this->info(sprintf('Emailed %d rule(s) to %s.', $count, $recipient));

        return self::SUCCESS;
    }
}
