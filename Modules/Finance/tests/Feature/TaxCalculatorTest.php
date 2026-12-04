<?php

namespace Modules\Finance\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Checkout\Services\CheckoutService;
use Modules\Finance\Database\Seeders\TaxSeeder;
use Modules\Finance\Models\TaxRate;
use Modules\Finance\Services\TaxCalculator;
use Modules\Finance\Services\TaxRateResolver;
use Tests\TestCase;

/**
 * T2: tax is read from `tax_rates`, not from a map in the code.
 *
 * The first test pins the exact behaviour the hardcoded map had (BD 5%, IN 18%, GB 20%,
 * US 0%, unknown 0%), so this refactor cannot drift silently. The others prove the
 * numbers come from the table: editing a row changes the answer, and a more specific
 * scope outranks a country-wide one.
 */
class TaxCalculatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(TaxSeeder::class);
    }

    public function test_behaviour_matches_the_old_hardcoded_map(): void
    {
        /** @var TaxCalculator $calculator */
        $calculator = app(TaxCalculator::class);

        $expected = [
            'Bangladesh' => 0.05,
            'BD'         => 0.05,
            'bangladesh' => 0.05,
            'India'      => 0.18,
            'IN'         => 0.18,
            'UK'         => 0.20,
            'GB'         => 0.20,
            'USA'        => 0.0,
            'US'         => 0.0,
        ];

        foreach ($expected as $country => $rate) {
            $this->assertEqualsWithDelta(
                $rate,
                $calculator->rateFor(['country' => $country]),
                0.00005,
                "Rate for {$country} changed."
            );
        }

        $this->assertSame(0.0, $calculator->rateFor(['country' => 'Canada']), 'Unknown countries fall back to the configured default.');
        $this->assertSame(0.0, $calculator->rateFor([]), 'An empty destination falls back too.');

        $this->assertSame(5.00, $calculator->calculate(100.00, ['country' => 'Bangladesh']));
        $this->assertSame(20.00, $calculator->calculate(100.00, ['country' => 'UK']));
        $this->assertSame(0.00, $calculator->calculate(100.00, ['country' => 'US']));
    }

    public function test_checkout_service_uses_the_same_calculator(): void
    {
        /** @var CheckoutService $checkout */
        $checkout = app(CheckoutService::class);

        // The preview path and the charge path must answer from one source.
        $this->assertSame(0.05, $checkout->taxRateFor(['country' => 'Bangladesh']));
        $this->assertSame(5.00, $checkout->calculateTax(100.00, ['country' => 'Bangladesh']));
        $this->assertSame(0.18, $checkout->taxRateFor(['country' => 'India']));
    }

    public function test_changing_the_row_changes_the_answer(): void
    {
        TaxRate::where('country', 'BD')->update(['rate' => 0.1500]);

        $calculator = app(TaxCalculator::class);

        $this->assertEqualsWithDelta(0.15, $calculator->rateFor(['country' => 'Bangladesh']), 0.00005);
        $this->assertSame(15.00, $calculator->calculate(100.00, ['country' => 'Bangladesh']));
    }

    public function test_more_specific_scopes_outrank_the_country_rate_then_priority_breaks_ties(): void
    {
        $calculator = app(TaxCalculator::class);

        TaxRate::create([
            'tax_class_id' => TaxRate::where('country', 'BD')->value('tax_class_id'),
            'country'      => 'BD',
            'state'        => 'Chattogram',
            'rate'         => 0.1000,
            'is_active'    => true,
        ]);

        $this->assertEqualsWithDelta(0.10, $calculator->rateFor(['country' => 'Bangladesh', 'state' => 'Chattogram']), 0.00005);
        $this->assertEqualsWithDelta(0.05, $calculator->rateFor(['country' => 'Bangladesh', 'state' => 'Dhaka']), 0.00005);

        // Priority decides between two equally specific rows.
        TaxRate::create([
            'tax_class_id' => TaxRate::where('country', 'BD')->value('tax_class_id'),
            'country'      => 'BD',
            'state'        => 'Chattogram',
            'rate'         => 0.1200,
            'priority'     => 10,
            'is_active'    => true,
        ]);

        $this->assertEqualsWithDelta(0.12, $calculator->rateFor(['country' => 'Bangladesh', 'state' => 'Chattogram']), 0.00005);
    }

    public function test_inactive_rates_are_ignored(): void
    {
        TaxRate::where('country', 'BD')->update(['is_active' => false]);

        $calculator = app(TaxCalculator::class);

        $this->assertSame(0.0, $calculator->rateFor(['country' => 'Bangladesh']));
        $this->assertNull(app(TaxRateResolver::class)->resolve(['country' => 'Bangladesh']), 'An inactive rate must not resolve.');
    }
}
