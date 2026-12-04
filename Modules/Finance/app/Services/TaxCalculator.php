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
        return $this->resolver->rateFor($destination, $categoryId);
    }

    public function calculate(float $subtotal, array $destination, ?int $categoryId = null): float
    {
        return round($subtotal * $this->rateFor($destination, $categoryId), 2);
    }
}
