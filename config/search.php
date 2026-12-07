<?php

/*
|--------------------------------------------------------------------------
| Search
|--------------------------------------------------------------------------
|
| P6: the search stack is configurable instead of hard-wired. `driver` decides
| which engine `SearchService` prefers; when it is `database` (the default, and
| what every local/test environment runs) Elasticsearch is never contacted and
| the SQL `LIKE` path answers the request. Set SEARCH_DRIVER=elasticsearch and
| point SEARCH_ELASTICSEARCH_HOSTS at a cluster to use the index.
|
*/

return [

    'driver' => env('SEARCH_DRIVER', 'database'),

    'elasticsearch' => [
        'hosts'   => array_filter(explode(',', (string) env('SEARCH_ELASTICSEARCH_HOSTS', 'localhost:9200'))),
        'retries' => (int) env('SEARCH_ELASTICSEARCH_RETRIES', 2),
    ],

    'index' => [
        'products' => env('SEARCH_PRODUCTS_INDEX', 'products'),

        // Analyzer/settings pushed on `search:index` so a fresh cluster gets the
        // same behaviour as an existing one.
        'settings' => [
            'number_of_shards'   => 1,
            'number_of_replicas' => 0,
            'analysis'           => [
                'analyzer' => [
                    'product_text' => [
                        'type'      => 'custom',
                        'tokenizer' => 'standard',
                        'filter'    => ['lowercase', 'asciifolding'],
                    ],
                ],
            ],
        ],
    ],

    'search' => [
        // Autocomplete rows per query and how long a suggestion is cached.
        'suggestions_count' => (int) env('SEARCH_SUGGESTIONS_COUNT', 10),
        'suggestions_ttl'   => (int) env('SEARCH_SUGGESTIONS_TTL', 3600),

        // Zero-result queries are logged for the analytics page; this window
        // bounds the report the admin dashboard reads.
        'zero_result_days'  => (int) env('SEARCH_ZERO_RESULT_DAYS', 30),
    ],

];
