<?php

namespace Modules\Checkout\Console;

use Illuminate\Console\Command;
use Modules\Checkout\Models\CheckoutIdempotencyKey;

class PruneCheckoutIdempotencyKeysCommand extends Command
{
    protected $signature = 'checkout:prune-idempotency-keys {--chunk=1000 : Maximum rows deleted per batch}';

    protected $description = 'Prune expired checkout idempotency keys in bounded batches to prevent unbounded table growth.';

    public function handle(): int
    {
        $chunkSize = max(100, (int) $this->option('chunk'));
        $totalDeleted = 0;

        do {
            $ids = CheckoutIdempotencyKey::query()
                ->where(function ($q) {
                    $q->where('expires_at', '<', now())
                        ->orWhere(function ($sq) {
                            $sq->whereNull('expires_at')
                                ->where('created_at', '<', now()->subDay());
                        });
                })
                ->limit($chunkSize)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $deleted = CheckoutIdempotencyKey::query()
                ->whereIn('id', $ids)
                ->delete();

            $totalDeleted += $deleted;
        } while ($ids->count() === $chunkSize);

        $this->info("Pruned {$totalDeleted} expired checkout idempotency key(s).");

        return self::SUCCESS;
    }
}
