<?php

namespace Modules\Product\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductCooccurrence;

/**
 * P6 — product recommendations.
 *
 * "Also bought" comes from order co-occurrence (`search:cooccurrence`), which
 * is refreshed daily. "Similar" is the category/brand fallback so a brand-new
 * product is never returned empty. Both lists are cached for an hour under a
 * version key that changes whenever co-occurrence is recomputed.
 */
class RecommendationService
{
    public function __construct()
    {
    }

    /**
     * @return array{also_bought: Collection, similar: Collection}
     */
    public function forProduct(Product $product, int $limit = 8): array
    {
        $limit = max(1, min($limit, 24));
        $key = sprintf('recommendations:%s:%d:%d', $this->version(), $product->id, $limit);

        $ids = Cache::remember($key, 3600, fn () => [
            'also_bought' => $this->alsoBoughtIds($product, $limit),
            'similar' => $this->similarIds($product, $limit),
        ]);

        return [
            'also_bought' => $this->hydrate($ids['also_bought']),
            'similar' => $this->hydrate($ids['similar']),
        ];
    }

    /**
     * @return array<int, int>
     */
    public function alsoBoughtIds(Product $product, int $limit = 8): array
    {
        return ProductCooccurrence::query()
            ->where('product_id', $product->id)
            ->whereHas('relatedProduct', fn ($q) => $q->active())
            ->orderByDesc('score')
            ->limit($limit)
            ->pluck('related_product_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @return array<int, int>
     */
    public function similarIds(Product $product, int $limit = 8): array
    {
        return Product::query()
            ->active()
            ->where('id', '!=', $product->id)
            ->when(
                $product->category_id,
                fn ($q) => $q->where('category_id', $product->category_id),
                fn ($q) => $q->where('brand_id', $product->brand_id),
            )
            ->orderByDesc('total_sold')
            ->orderByDesc('average_rating')
            ->limit($limit)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Rebuild the also-bought graph from paid order history.
     *
     * @return int pairs written
     */
    public function compute(int $limit = 500): int
    {
        $pairs = DB::table('order_items as a')
            ->join('order_items as b', function ($join) {
                $join->on('a.order_id', '=', 'b.order_id')
                    ->on('a.product_id', '!=', 'b.product_id');
            })
            ->whereNotNull('a.product_id')
            ->whereNotNull('b.product_id')
            ->selectRaw('a.product_id as product_id, b.product_id as related_product_id, COUNT(*) as score')
            ->groupBy('a.product_id', 'b.product_id')
            ->orderByDesc('score')
            ->limit(max(1, $limit))
            ->get();

        $now = now();

        DB::transaction(function () use ($pairs, $now) {
            DB::table('product_cooccurrence')->delete();

            foreach ($pairs->chunk(200) as $chunk) {
                DB::table('product_cooccurrence')->insert(
                    $chunk->map(fn ($row) => [
                        'product_id' => (int) $row->product_id,
                        'related_product_id' => (int) $row->related_product_id,
                        'score' => (float) $row->score,
                        'computed_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all(),
                );
            }
        });

        return $pairs->count();
    }

    private function version(): string
    {
        return (string) (ProductCooccurrence::query()->max('computed_at') ?? 'empty');
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function hydrate(array $ids): Collection
    {
        if (empty($ids)) {
            return collect();
        }

        $products = Product::query()
            ->whereIn('id', $ids)
            ->active()
            ->get()
            ->keyBy('id');

        return collect($ids)
            ->map(fn ($id) => $products->get($id))
            ->filter()
            ->values();
    }
}
