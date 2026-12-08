<?php

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

uses(TestCase::class);

/**
 * P7 — the scheduled alert run has to reach a person.
 *
 * Cron discards `schedule:run`'s exit code, so the schedule entry itself must
 * mail the alarm whenever a mailbox is configured; the exit code remains for a
 * monitor that does look at it.
 */
function setAlertRecipient(?string $recipient): void
{
    if ($recipient === null) {
        putenv('ALERT_EMAIL');
        unset($_ENV['ALERT_EMAIL'], $_SERVER['ALERT_EMAIL']);

        return;
    }

    putenv("ALERT_EMAIL={$recipient}");
    $_ENV['ALERT_EMAIL'] = $recipient;
    $_SERVER['ALERT_EMAIL'] = $recipient;
}

afterEach(function () {
    setAlertRecipient(null);
});

it('schedules a notifying run when a mailbox is configured', function () {
    setAlertRecipient('oncall@example.com');

    // The schedule is built while the application boots, so the recipient has
    // to exist before boot — exactly as it does in a real .env.
    $this->refreshApplication();

    Artisan::call('schedule:list');

    expect(Artisan::output())->toContain('alerts:check --notify');
});

it('schedules a plain evaluation when no mailbox is configured', function () {
    setAlertRecipient(null);

    $this->refreshApplication();

    Artisan::call('schedule:list');

    $output = Artisan::output();

    expect($output)->toContain('alerts:check')
        ->and($output)->not->toContain('--notify');
});
