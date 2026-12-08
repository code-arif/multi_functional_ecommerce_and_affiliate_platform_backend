<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/**
 * P7 — `logs:prune` applies each daily channel's retention to the files it has
 * already rotated, and never deletes the same file twice.
 */
function logsTmpDir(): string
{
    $dir = storage_path('framework/testing/logs-' . Str::random(8));
    mkdir($dir, 0775, true);

    return $dir;
}

function writeRotatedLog(string $dir, string $channel, string $date, int $bytes = 8): string
{
    $path = "{$dir}/{$channel}-{$date}.log";
    file_put_contents($path, str_repeat('x', $bytes));

    return $path;
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-20 02:30:00'));

    // Only the channels a test declares exist: the real ones point at the live
    // log directory, which a test must never delete from.
    config(['logging.channels' => []]);
});

afterEach(function () {
    Carbon::setTestNow();

    foreach (glob(storage_path('framework/testing/logs-*')) ?: [] as $dir) {
        File::deleteDirectory($dir);
    }
});

it('deletes rotated files past retention and keeps the boundary day', function () {
    $dir = logsTmpDir();

    config(['logging.channels' => [
        'orders' => ['driver' => 'daily', 'path' => "{$dir}/orders.log", 'days' => 3],
    ]]);

    $old = writeRotatedLog($dir, 'orders', '2026-06-16');
    $boundary = writeRotatedLog($dir, 'orders', '2026-06-17');
    $recent = writeRotatedLog($dir, 'orders', '2026-06-19');

    $this->artisan('logs:prune')->assertExitCode(0);

    expect(file_exists($old))->toBeFalse()
        ->and(file_exists($boundary))->toBeTrue()
        ->and(file_exists($recent))->toBeTrue();
});

it('is idempotent: a second run removes nothing', function () {
    $dir = logsTmpDir();

    config(['logging.channels' => [
        'orders' => ['driver' => 'daily', 'path' => "{$dir}/orders.log", 'days' => 3],
    ]]);

    writeRotatedLog($dir, 'orders', '2026-06-10');
    writeRotatedLog($dir, 'orders', '2026-06-11');

    $this->artisan('logs:prune')->assertExitCode(0);
    expect(glob("{$dir}/orders-*.log"))->toBeEmpty();

    Artisan::call('logs:prune');

    expect(Artisan::output())->toContain('Removed 0 log file(s)');
});

it('reports what it would remove without deleting on a dry run', function () {
    $dir = logsTmpDir();

    config(['logging.channels' => [
        'orders' => ['driver' => 'daily', 'path' => "{$dir}/orders.log", 'days' => 3],
    ]]);

    $old = writeRotatedLog($dir, 'orders', '2026-06-01');

    Artisan::call('logs:prune', ['--dry-run' => true]);

    expect(file_exists($old))->toBeTrue()
        ->and(Artisan::output())->toContain('Would remove 1 log file(s)');

    // The real run then does the work.
    Artisan::call('logs:prune');
    expect(file_exists($old))->toBeFalse();
});

it('honours each channel own retention setting', function () {
    $dir = logsTmpDir();

    config(['logging.channels' => [
        'orders' => ['driver' => 'daily', 'path' => "{$dir}/orders.log", 'days' => 3],
        'payments' => ['driver' => 'daily', 'path' => "{$dir}/payments.log", 'days' => 30],
    ]]);

    $orderLog = writeRotatedLog($dir, 'orders', '2026-06-16');
    $paymentLog = writeRotatedLog($dir, 'payments', '2026-06-16');

    $this->artisan('logs:prune')->assertExitCode(0);

    expect(file_exists($orderLog))->toBeFalse()
        ->and(file_exists($paymentLog))->toBeTrue();
});

it('lets the days option override retention for a single run', function () {
    $dir = logsTmpDir();

    config(['logging.channels' => [
        'orders' => ['driver' => 'daily', 'path' => "{$dir}/orders.log", 'days' => 3],
    ]]);

    $file = writeRotatedLog($dir, 'orders', '2026-06-18');

    // Three days of retention keeps the 18th (cutoff is the 17th).
    $this->artisan('logs:prune', ['--channel' => 'orders'])->assertExitCode(0);
    expect(file_exists($file))->toBeTrue();

    // One day narrows the cutoff to the 19th, so it goes.
    $this->artisan('logs:prune', ['--channel' => 'orders', '--days' => 1])->assertExitCode(0);
    expect(file_exists($file))->toBeFalse();
});

it('never touches a single-file channel, which cannot be rotated', function () {
    $dir = logsTmpDir();
    $path = "{$dir}/single.log";
    file_put_contents($path, 'still needed');

    config(['logging.channels' => [
        'single' => ['driver' => 'single', 'path' => $path],
    ]]);

    Artisan::call('logs:prune', ['--days' => 1]);

    expect(file_exists($path))->toBeTrue()
        ->and(file_get_contents($path))->toBe('still needed')
        ->and(Artisan::output())->toContain('not rotated');
});

it('skips channels without a file path instead of guessing', function () {
    config(['logging.channels' => [
        'stderr' => ['driver' => 'monolog', 'handler' => 'stream'],
        'null' => ['driver' => 'monolog', 'handler' => 'null'],
    ]]);

    $this->artisan('logs:prune')->assertExitCode(0);
});

it('fails when asked for a channel that is not configured', function () {
    $this->artisan('logs:prune', ['--channel' => 'nope'])->assertExitCode(1);
});

it('computes retention from the fallback when a channel declares no days', function () {
    $dir = logsTmpDir();

    config([
        'ecommerce.logs.default_retention_days' => 45,
        'logging.channels' => [
            'queue' => ['driver' => 'daily', 'path' => "{$dir}/queue.log"],
        ],
    ]);

    $withinFallback = writeRotatedLog($dir, 'queue', '2026-05-20'); // 31 days old
    $pastFallback = writeRotatedLog($dir, 'queue', '2026-01-01');   // 170 days old

    $this->artisan('logs:prune')->assertExitCode(0);

    expect(file_exists($withinFallback))->toBeTrue()
        ->and(file_exists($pastFallback))->toBeFalse();
});
