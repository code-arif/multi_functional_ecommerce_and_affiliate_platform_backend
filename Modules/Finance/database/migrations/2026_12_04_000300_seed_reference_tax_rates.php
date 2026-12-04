<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Guarantees that a freshly migrated database already charges tax.
 *
 * The rates used to be a PHP array in CheckoutService, so deploying the code was enough.
 * Now that they are rows, a deploy that ran `migrate` but not `db:seed` would silently
 * charge 0% in BD/IN/GB. This migration closes that gap on the deployment path itself,
 * without touching the two migrations that are already applied.
 *
 * It is deliberately **insert-only**:
 *   - an existing rate for the same scope is left exactly as the operator set it
 *     (rate, is_active, priority, effective window and inclusive flag are never rewritten);
 *   - a missing rate is inserted, so a deleted reference row comes back;
 *   - running it again inserts nothing, so no duplicate can appear.
 *
 * The values are frozen here on purpose (not read from TaxSeeder) so a later seeder edit
 * cannot retroactively change what this historical migration does.
 */
return new class extends Migration
{
    private const CLASS_CODE = 'standard';

    private const CLASS_NAME = 'Standard';

    /** Identical to the map CheckoutService carried: BD 5%, IN 18%, GB 20%, US 0%. */
    private const RATES = [
        'BD' => 0.0500,
        'IN' => 0.1800,
        'GB' => 0.2000,
        'US' => 0.0000,
    ];

    public function up(): void
    {
        if (! Schema::hasTable('tax_classes') || ! Schema::hasTable('tax_rates')) {
            return;
        }

        $classId = $this->taxClassId();

        if ($classId === null) {
            return;
        }

        foreach (self::RATES as $country => $rate) {
            if ($this->rateExists($classId, $country)) {
                continue;
            }

            DB::table('tax_rates')->insert([
                'uuid'           => (string) Str::uuid(),
                'tax_class_id'   => $classId,
                'country'        => $country,
                'state'          => null,
                'city'           => null,
                'category_id'    => null,
                'rate'           => $rate,
                'is_inclusive'   => false,
                'priority'       => 0,
                'effective_from' => null,
                'effective_to'   => null,
                'is_active'      => true,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }
    }

    /**
     * No-op: reference rates are configuration an operator may now depend on (or have
     * edited). Rolling back the code must not delete rows it did not necessarily create;
     * re-running `up()` is harmless because it is insert-only.
     */
    public function down(): void
    {
        //
    }

    /**
     * The class the resolver actually reads: the default one, else `standard`, else a new
     * `standard` row. An existing class is never modified.
     */
    private function taxClassId(): ?int
    {
        $defaultId = DB::table('tax_classes')->where('is_default', true)->orderBy('id')->value('id');

        if ($defaultId !== null) {
            return (int) $defaultId;
        }

        $standardId = DB::table('tax_classes')->where('code', self::CLASS_CODE)->value('id');

        if ($standardId !== null) {
            return (int) $standardId;
        }

        return (int) DB::table('tax_classes')->insertGetId([
            'uuid'       => (string) Str::uuid(),
            'name'       => self::CLASS_NAME,
            'code'       => self::CLASS_CODE,
            'is_default' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Country-wide row for this class: null state/city/category means "the whole country". */
    private function rateExists(int $classId, string $country): bool
    {
        return DB::table('tax_rates')
            ->where('tax_class_id', $classId)
            ->where('country', $country)
            ->whereNull('state')
            ->whereNull('city')
            ->whereNull('category_id')
            ->exists();
    }
};
