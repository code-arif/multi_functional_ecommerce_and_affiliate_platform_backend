<?php

namespace Modules\Cms\Services;

use Modules\Catalog\Models\Category;
use Modules\Cms\Models\CmsPage;
use Modules\Core\Models\Setting;
use Modules\Product\Models\Product;

/**
 * The surviving SEO surface after Part 3b-iii.
 *
 * The five /api/v1/seo/* routes and their canonical/OpenGraph/Twitter/JSON-LD
 * builders were deleted with the legacy `App\Services\Seo\SeoService`: they had
 * 0 consumers in all three panels, Postman and customer-front, and the Next.js
 * storefront emits its own <head> metadata and JSON-LD from local data.
 *
 * What is left:
 *  - getHomepageMeta() — the `seo` key of /api/v1/cms/homepage.
 *  - generateSitemap()  — the scheduled `sitemap:generate` command.
 */
class SeoService
{
    public function getHomepageMeta(): array
    {
        return [
            'title' => Setting::getValue('seo_home_title', config('app.name')),
            'description' => Setting::getValue('seo_home_description', ''),
            'keywords' => Setting::getValue('seo_home_keywords', ''),
        ];
    }

    /**
     * Build the sitemap XML.
     *
     * Chunked so a large catalogue streams in batches instead of loading every
     * row at once; the previous module copy loaded the whole catalogue with
     * get(). The base URL comes from config('app.url') rather than url(), so
     * the scheduled CLI run does not fall back to the request host.
     */
    public function generateSitemap(): string
    {
        $base = rtrim((string) config('app.url'), '/');

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";

        // Homepage
        $xml .= $this->urlTag($base, now()->toDateString(), 'daily', '1.0');

        // Products
        Product::active()->select('slug', 'updated_at')->chunk(200, function ($products) use (&$xml, $base) {
            foreach ($products as $product) {
                $xml .= $this->urlTag(
                    $base."/product/{$product->slug}",
                    $product->updated_at->toDateString(),
                    'weekly',
                    '0.8'
                );
            }
        });

        // Categories
        Category::active()->select('slug', 'updated_at')->chunk(100, function ($categories) use (&$xml, $base) {
            foreach ($categories as $category) {
                $xml .= $this->urlTag(
                    $base."/category/{$category->slug}",
                    $category->updated_at->toDateString(),
                    'weekly',
                    '0.7'
                );
            }
        });

        // CMS Pages
        CmsPage::published()->select('slug', 'updated_at')->each(function ($page) use (&$xml, $base) {
            $xml .= $this->urlTag(
                $base."/{$page->slug}",
                $page->updated_at->toDateString(),
                'monthly',
                '0.5'
            );
        });

        $xml .= '</urlset>';

        return $xml;
    }

    private function urlTag(string $loc, string $lastmod, string $changefreq, string $priority): string
    {
        return "  <url>\n"
            ."    <loc>{$loc}</loc>\n"
            ."    <lastmod>{$lastmod}</lastmod>\n"
            ."    <changefreq>{$changefreq}</changefreq>\n"
            ."    <priority>{$priority}</priority>\n"
            ."  </url>\n";
    }
}
