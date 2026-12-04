<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Modules\Core\Services\Cache\CacheService;

class WarmCacheCommand extends Command
{
    protected $signature = 'cache:warm';

    protected $description = 'Pre-warm critical application caches (categories, settings, homepage)';

    public function handle(CacheService $cache): int
    {
        $this->info('Warming critical caches (category tree, settings, homepage)...');

        $cache->warmCriticalCaches();

        $this->info('Cache warmed successfully.');

        return self::SUCCESS;
    }
}
