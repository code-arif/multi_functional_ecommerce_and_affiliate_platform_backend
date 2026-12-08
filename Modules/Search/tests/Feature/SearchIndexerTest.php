<?php

namespace Modules\Search\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Product\Models\Product;
use Modules\Search\Models\ProductIndexStatus;
use Modules\Search\Services\ElasticsearchService;
use Modules\Search\Services\IndexerService;
use Tests\TestCase;

/**
 * P6 — `search:index` keeps the products index (and its status table) truthful.
 */
class SearchIndexerTest extends TestCase
{
    use RefreshDatabase;

    private function engine(bool $accepts = true, bool $available = true): ElasticsearchService
    {
        return new class($accepts, $available) extends ElasticsearchService
        {
            public array $indexed = [];

            public array $removed = [];

            public function __construct(private bool $accepts, private bool $available)
            {
            }

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function indexProduct(Product $product): bool
            {
                if (! $this->accepts) {
                    return false;
                }

                $this->indexed[] = $product->id;

                return true;
            }

            public function removeProduct(int $productId): bool
            {
                $this->removed[] = $productId;

                return true;
            }
        };
    }

    public function test_the_database_driver_indexes_nothing_and_records_nothing(): void
    {
        Product::factory()->create(['status' => 'active']);

        $indexer = new IndexerService($this->engine());
        $result = $indexer->reindex();

        $this->assertTrue($result['skipped']);
        $this->assertSame('database', $result['driver']);
        $this->assertSame(0, ProductIndexStatus::count());
    }

    public function test_the_command_is_a_truthful_no_op_on_the_database_driver(): void
    {
        Product::factory()->create(['status' => 'active']);

        $this->artisan('search:index')
            ->expectsOutputToContain('needs no index')
            ->assertExitCode(0);

        $this->assertSame(0, ProductIndexStatus::count());
    }

    public function test_a_full_reindex_indexes_active_products_and_records_status(): void
    {
        config(['search.driver' => 'elasticsearch']);

        $active = Product::factory()->count(2)->create(['status' => 'active']);
        Product::factory()->create(['status' => 'draft']);

        $engine = $this->engine();
        $result = (new IndexerService($engine))->reindex();

        $this->assertFalse($result['skipped']);
        $this->assertSame(2, $result['indexed']);
        $this->assertSame(0, $result['failed']);
        $this->assertSame($active->pluck('id')->sort()->values()->all(), collect($engine->indexed)->sort()->values()->all());

        $this->assertSame(2, ProductIndexStatus::where('status', 'indexed')->count());
        $this->assertNotNull(ProductIndexStatus::first()->indexed_at);
    }

    public function test_a_rejected_document_is_recorded_as_failed(): void
    {
        config(['search.driver' => 'elasticsearch']);

        $product = Product::factory()->create(['status' => 'active']);

        $result = (new IndexerService($this->engine(accepts: false)))->reindex();

        $this->assertSame(0, $result['indexed']);
        $this->assertSame(1, $result['failed']);

        $status = ProductIndexStatus::where('product_id', $product->id)->first();
        $this->assertSame('failed', $status->status);
        $this->assertNull($status->indexed_at);
        $this->assertNotNull($status->error);
    }

    public function test_an_unavailable_cluster_fails_loudly_instead_of_pretending_to_index(): void
    {
        config(['search.driver' => 'elasticsearch']);

        Product::factory()->create(['status' => 'active']);

        $result = (new IndexerService($this->engine(available: false)))->reindex();

        $this->assertTrue($result['skipped']);
        $this->assertSame('Elasticsearch unavailable', $result['error']);

        $this->artisan('search:index')->assertExitCode(1);
    }

    public function test_pruning_removes_documents_for_products_that_left_the_catalogue(): void
    {
        config(['search.driver' => 'elasticsearch']);

        $active = Product::factory()->create(['status' => 'active']);
        $archived = Product::factory()->create(['status' => 'draft']);

        ProductIndexStatus::create(['product_id' => $active->id, 'status' => 'indexed', 'indexed_at' => now()]);
        ProductIndexStatus::create(['product_id' => $archived->id, 'status' => 'indexed', 'indexed_at' => now()]);

        $engine = $this->engine();
        $removed = (new IndexerService($engine))->prune();

        $this->assertSame(1, $removed);
        $this->assertSame([$archived->id], $engine->removed);
        $this->assertSame(1, ProductIndexStatus::count());
        $this->assertSame($active->id, ProductIndexStatus::first()->product_id);
    }
}
