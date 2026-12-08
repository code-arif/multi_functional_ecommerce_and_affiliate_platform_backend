<?php

namespace Modules\Search\Services;

use Modules\Product\Models\Product;
use Modules\Search\Models\ProductIndexStatus;

/**
 * P6 — owns the products index lifecycle.
 *
 * The `database` driver is the default: it never touches a cluster, so the
 * command is a truthful no-op there (and no status rows are written, because
 * nothing was indexed). Under the `elasticsearch` driver every product gets a
 * `product_index_status` row describing the last attempt, so a failed document
 * is visible instead of silently missing from search.
 */
class IndexerService
{
    public function __construct(private ElasticsearchService $engine)
    {
    }

    public function driver(): string
    {
        return (string) config('search.driver', 'database');
    }

    /**
     * Whether documents can actually be written to an engine right now.
     */
    public function engineActive(): bool
    {
        return $this->driver() === 'elasticsearch' && $this->engine->isAvailable();
    }

    /**
     * Index a single product and record the outcome.
     */
    public function index(Product $product): bool
    {
        if (! $this->engineActive()) {
            return false;
        }

        $indexed = $this->engine->indexProduct($product->loadMissing(['category', 'brand']));

        $this->record($product->id, $indexed, $indexed ? null : 'Elasticsearch rejected the document');

        return $indexed;
    }

    /**
     * Remove a product from the index (archived/deleted catalogue rows).
     */
    public function forget(int $productId): bool
    {
        if (! $this->engineActive()) {
            return false;
        }

        $removed = $this->engine->removeProduct($productId);
        ProductIndexStatus::query()->where('product_id', $productId)->delete();

        return $removed;
    }

    /**
     * Full reindex of every active product.
     *
     * @return array{driver: string, indexed: int, failed: int, skipped: bool, error: ?string}
     */
    public function reindex(int $chunk = 200): array
    {
        $driver = $this->driver();

        if ($driver !== 'elasticsearch') {
            return [
                'driver' => $driver,
                'indexed' => 0,
                'failed' => 0,
                'skipped' => true,
                'error' => null,
            ];
        }

        if (! $this->engine->isAvailable()) {
            return [
                'driver' => $driver,
                'indexed' => 0,
                'failed' => 0,
                'skipped' => true,
                'error' => 'Elasticsearch unavailable',
            ];
        }

        if (! $this->engine->indexExists()) {
            $this->engine->createIndex();
        }

        $indexed = 0;
        $failed = 0;

        Product::query()->active()->with(['category', 'brand'])
            ->chunkById(max(1, $chunk), function ($products) use (&$indexed, &$failed) {
                foreach ($products as $product) {
                    if ($this->engine->indexProduct($product)) {
                        $indexed++;
                        $this->record($product->id, true);
                    } else {
                        $failed++;
                        $this->record($product->id, false, 'Elasticsearch rejected the document');
                    }
                }
            });

        return [
            'driver' => $driver,
            'indexed' => $indexed,
            'failed' => $failed,
            'skipped' => false,
            'error' => null,
        ];
    }

    /**
     * Drop documents for products that are no longer active.
     *
     * @return int number of products removed from the index
     */
    public function prune(): int
    {
        if (! $this->engineActive()) {
            return 0;
        }

        $stale = ProductIndexStatus::query()
            ->whereNotIn('product_id', Product::query()->active()->select('id'))
            ->get();

        $removed = 0;
        foreach ($stale as $status) {
            if ($this->engine->removeProduct($status->product_id)) {
                $removed++;
            }
            $status->delete();
        }

        return $removed;
    }

    private function record(int $productId, bool $indexed, ?string $error = null): void
    {
        ProductIndexStatus::query()->updateOrCreate(
            ['product_id' => $productId],
            [
                'status' => $indexed ? ProductIndexStatus::STATUS_INDEXED : ProductIndexStatus::STATUS_FAILED,
                'indexed_at' => $indexed ? now() : null,
                'error' => $indexed ? null : $error,
            ],
        );
    }
}
