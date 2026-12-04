<?php

namespace Modules\Finance\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Finance\Models\TaxClass;
use Modules\Finance\Models\TaxRate;

/**
 * The rates the platform charges today, moved out of code and into data.
 *
 * Values are exactly the rates the platform charged while they were hardcoded in
 * CheckoutService, so seeding this changes no total by itself: BD 5%, IN 18%, GB
 * (UK) 20%, US 0%. Idempotent — re-running updates the rows instead of duplicating
 * them.
 */
class TaxSeeder extends Seeder
{
    private const RATES = [
        'BD' => 0.0500, // Bangladesh
        'IN' => 0.1800, // India
        'GB' => 0.2000, // United Kingdom
        'US' => 0.0000, // United States
    ];

    public function run(): void
    {
        $standard = TaxClass::firstOrCreate(
            ['code' => 'standard'],
            ['name' => 'Standard', 'is_default' => true],
        );

        foreach (self::RATES as $country => $rate) {
            TaxRate::updateOrCreate(
                [
                    'tax_class_id' => $standard->id,
                    'country'      => $country,
                    'state'        => null,
                    'city'         => null,
                    'category_id'  => null,
                ],
                [
                    'rate'           => $rate,
                    'is_inclusive'   => false,
                    'priority'       => 0,
                    'effective_from' => null,
                    'effective_to'   => null,
                    'is_active'      => true,
                ],
            );
        }
    }
}
