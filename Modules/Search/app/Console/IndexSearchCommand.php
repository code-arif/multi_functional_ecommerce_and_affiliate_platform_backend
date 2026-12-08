<?php

namespace Modules\Search\Console;

use Illuminate\Console\Command;
use Modules\Search\Services\IndexerService;

class IndexSearchCommand extends Command
{
    protected $signature = 'search:index
        {--chunk=200 : Products read per batch}
        {--prune : Also remove documents for products that are no longer active}';

    protected $description = 'Build or refresh the products search index';

    public function handle(IndexerService $indexer): int
    {
        $result = $indexer->reindex((int) $this->option('chunk'));

        if ($result['skipped']) {
            if ($result['error']) {
                $this->error('Indexing skipped: ' . $result['error']);

                return self::FAILURE;
            }

            $this->info("Search driver [{$result['driver']}] needs no index — the SQL path answers queries.");

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'Indexed %d products, %d failed (driver: %s).',
            $result['indexed'],
            $result['failed'],
            $result['driver'],
        ));

        if ($this->option('prune')) {
            $removed = $indexer->prune();
            $this->info("Pruned {$removed} inactive products from the index.");
        }

        return $result['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
