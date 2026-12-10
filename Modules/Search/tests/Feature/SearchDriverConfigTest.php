<?php

namespace Modules\Search\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Search\Services\ElasticsearchService;
use Modules\Search\Services\SearchService;
use Tests\TestCase;

/**
 * P6 — search is driver-driven: `database` by default, Elasticsearch opt-in.
 */
class SearchDriverConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_default_driver_is_the_database(): void
    {
        // phpunit.xml does not set SEARCH_DRIVER, so the config default applies.
        $this->assertSame('database', config('search.driver'));
        $this->assertSame('products', config('search.index.products'));
        $this->assertSame(10, config('search.search.suggestions_count'));
        $this->assertSame(30, config('search.search.zero_result_days'));
    }

    public function test_the_database_driver_never_contacts_elasticsearch(): void
    {
        config(['search.driver' => 'database', 'search.elasticsearch.hosts' => ['127.0.0.1:1']]);

        $service = new ElasticsearchService;

        $this->assertFalse($service->isAvailable());
    }

    public function test_the_sql_path_answers_without_a_cluster(): void
    {
        $results = app(SearchService::class)->search('zebra', [], 10);

        // The LIKE fallback returns a paginator, not an Elasticsearch payload.
        $this->assertInstanceOf(LengthAwarePaginator::class, $results);
        $this->assertSame(0, $results->total());
    }
}
