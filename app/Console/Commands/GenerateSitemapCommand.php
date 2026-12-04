<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Modules\Cms\Services\SeoService;

class GenerateSitemapCommand extends Command
{
    protected $signature = 'sitemap:generate';

    protected $description = 'Generate the XML sitemap for crawlers';

    public function handle(SeoService $seoService): int
    {
        $this->info('Generating sitemap...');

        $xml = $seoService->generateSitemap();

        // Written straight into the web root. This project has no
        // `storage:link` (`public/storage` does not exist), so the old
        // Storage::disk('public') write produced a file with no public URL.
        File::put(public_path('sitemap.xml'), $xml);

        $urlCount = substr_count($xml, '<url>');
        $this->info("Sitemap generated with {$urlCount} URLs.");
        $this->info('   → Saved to: public/sitemap.xml');

        return self::SUCCESS;
    }
}
