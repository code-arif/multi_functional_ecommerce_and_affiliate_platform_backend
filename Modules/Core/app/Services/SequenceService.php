<?php

namespace Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\Sequence;

class SequenceService
{
    /**
     * Atomically generate the next strictly increasing integer for a named sequence.
     *
     * Uses row-level pessimistic locking (`lockForUpdate`) inside a short retryable
     * transaction, seeding from `$seedBaseline` once on first creation so existing
     * databases migrate seamlessly without duplicate collisions.
     */
    public function next(string $name, ?callable $seedBaseline = null): int
    {
        return DB::transaction(function () use ($name, $seedBaseline) {
            $row = Sequence::query()
                ->where('name', $name)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                $baseline = $seedBaseline ? max(0, (int) $seedBaseline()) : 0;
                $now = now();

                Sequence::query()->insertOrIgnore([
                    'name'          => $name,
                    'current_value' => $baseline,
                    'created_at'    => $now,
                    'updated_at'    => $now,
                ]);

                $row = Sequence::query()
                    ->where('name', $name)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $nextValue = (int) $row->current_value + 1;
            $row->update(['current_value' => $nextValue]);

            return $nextValue;
        }, 3);
    }

    /**
     * Format a human-readable document code without ever truncating sequences >= 1,000,000.
     */
    public function formatDocumentNumber(string $prefix, int $sequence, int $minDigits = 6): string
    {
        return $prefix . str_pad((string) $sequence, $minDigits, '0', STR_PAD_LEFT);
    }

    /**
     * Extract the trailing numeric sequence from strings like `ORD-2026-000001` or `ORD-2026-1250000`.
     */
    public static function extractTrailingNumber(?string $documentNumber): int
    {
        if (! $documentNumber) {
            return 0;
        }

        $tail = Str::afterLast($documentNumber, '-');

        return ctype_digit($tail) ? (int) $tail : 0;
    }
}
