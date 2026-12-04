<?php

namespace Modules\Finance\Services;

/**
 * The single entry point for "what tax applies here".
 *
 * Checkout preview, order creation and the calculate-tax endpoint all call this, so the
 * quoted rate and the charged rate cannot diverge.
 */
class TaxCalculator
{
    public function __construct(private TaxRateResolver $resolver) {}

    public function rateFor(array $destination, ?int $categoryId = null): float
    {
        return $this->rateWithClassFor($destination, $categoryId)['rate'];
    }

    /**
     * The rate to charge **and** the tax class it came from, in one lookup, so an order
     * line can record which class it was taxed under. A configured default carries no
     * class (null), which is honest: no row matched.
     *
     * @return array{rate: float, tax_class_id: int|null}
     */
    public function rateWithClassFor(array $destination, ?int $categoryId = null): array
    {
        $row = $this->resolver->resolve($destination, $categoryId);

        return [
            'rate'         => $row ? (float) $row->rate : (float) config('ecommerce.tax.default_rate', 0.0),
            'tax_class_id' => $row?->tax_class_id,
        ];
    }

    public function calculate(float $subtotal, array $destination, ?int $categoryId = null): float
    {
        return round($subtotal * $this->rateFor($destination, $categoryId), 2);
    }
}
