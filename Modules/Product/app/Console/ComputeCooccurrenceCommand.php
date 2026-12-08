<?php

namespace Modules\Product\Console;

use Illuminate\Console\Command;
use Modules\Product\Services\RecommendationService;

class ComputeCooccurrenceCommand extends Command
{
    protected $signature = 'search:cooccurrence {--limit=500 : Maximum product pairs kept}';

    protected $description = 'Rebuild the also-bought graph from order history';

    public function handle(RecommendationService $recommendations): int
    {
        $pairs = $recommendations->compute((int) $this->option('limit'));

        $this->info("Wrote {$pairs} product co-occurrence pairs.");

        return self::SUCCESS;
    }
}
