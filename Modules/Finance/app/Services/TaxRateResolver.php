<?php

namespace Modules\Finance\Services;

use Modules\Finance\Models\TaxClass;
use Modules\Finance\Models\TaxRate;

/**
 * Turns a destination into a rate by reading `tax_rates`.
 *
 * This replaces the country map that used to live in CheckoutService (and a second,
 * duplicated copy in CheckoutController). Nothing about a jurisdiction is hardcoded
 * any more: the seeder writes the same rates the map carried, so behaviour is identical
 * for the fixtures that exist, but changing a rate is now a data change.
 */
class TaxRateResolver
{
    /**
     * Country spellings the old map accepted, mapped to the ISO-3166 alpha-2 codes the
     * table stores. Kept so `Bangladesh`, `UK` and `USA` resolve exactly as before.
     */
    private const COUNTRY_ALIASES = [
        'bangladesh' => 'BD',
        'bd'         => 'BD',
        'india'      => 'IN',
        'in'         => 'IN',
        'uk'         => 'GB',
        'gb'         => 'GB',
        'united kingdom' => 'GB',
        'great britain'  => 'GB',
        'usa'        => 'US',
        'us'         => 'US',
        'united states' => 'US',
        'united states of america' => 'US',
    ];

    /**
     * Most specific active rate for the destination, or null when nothing matches.
     *
     * A null scope column means "applies to any value at that level", so a country-wide
     * row answers a request that also names a state, while a state row outranks it.
     */
    public function resolve(array $destination, ?int $categoryId = null, ?int $taxClassId = null): ?TaxRate
    {
        $country = $this->countryCode($destination['country'] ?? null);
        $state = $this->normalise($destination['state'] ?? null);
        $city = $this->normalise($destination['city'] ?? null);
        $today = now()->toDateString();

        return TaxRate::query()
            ->active()
            ->where('tax_class_id', $taxClassId ?? $this->defaultClassId())
            ->where(fn ($q) => $q->whereNull('country')->orWhere('country', $country))
            ->where(fn ($q) => $q->whereNull('state')->orWhere('state', $state))
            ->where(fn ($q) => $q->whereNull('city')->orWhere('city', $city))
            ->where(fn ($q) => $q->whereNull('category_id')->orWhere('category_id', $categoryId))
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            // Specificity first (category, city, state, country), then configured priority.
            ->orderByRaw('case when category_id is null then 1 else 0 end')
            ->orderByRaw('case when city is null then 1 else 0 end')
            ->orderByRaw('case when state is null then 1 else 0 end')
            ->orderByRaw('case when country is null then 1 else 0 end')
            ->orderByDesc('priority')
            ->orderBy('id')
            ->first();
    }

    /**
     * The rate to charge, falling back to the configured default when no row matches.
     *
     * The default is 0.00 — the same answer the old map gave for an unknown country —
     * and it is configuration, not a hardcoded jurisdiction.
     */
    public function rateFor(array $destination, ?int $categoryId = null): float
    {
        $rate = $this->resolve($destination, $categoryId);

        return $rate
            ? (float) $rate->rate
            : (float) config('ecommerce.tax.default_rate', 0.0);
    }

    private function defaultClassId(): ?int
    {
        return TaxClass::query()->where('is_default', true)->value('id');
    }

    private function countryCode(?string $country): ?string
    {
        $key = strtolower(trim((string) $country));

        if ($key === '') {
            return null;
        }

        if (isset(self::COUNTRY_ALIASES[$key])) {
            return self::COUNTRY_ALIASES[$key];
        }

        // Already an ISO code (any case); anything longer is not one.
        return strlen($key) === 2 ? strtoupper($key) : null;
    }

    private function normalise(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
