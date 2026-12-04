<?php

namespace Modules\Cms\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Catalog\Models\Category;
use Modules\Cms\Models\CmsPage;
use Modules\Cms\Services\SeoService;
use Modules\Product\Models\Product;
use Tests\TestCase;

class SitemapGenerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_generates_a_sitemap_from_the_module_models(): void
    {
        $category = Category::create([
            'name' => 'Phones',
            'slug' => 'phones',
            'is_active' => true,
            'status' => 'active',
        ]);

        Product::create([
            'name' => 'Phone X',
            'slug' => 'phone-x',
            'sku' => 'PHONE-X',
            'status' => 'active',
            'category_id' => $category->id,
        ]);

        Product::create([
            'name' => 'Draft Phone',
            'slug' => 'draft-phone',
            'status' => 'draft',
        ]);

        CmsPage::create([
            'title' => 'About Us',
            'slug' => 'about-us',
            'is_published' => true,
            'published_at' => now()->subDay(),
        ]);

        $xml = app(SeoService::class)->generateSitemap();

        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        $this->assertNotFalse(simplexml_load_string($xml), 'Sitemap output is not valid XML.');

        $this->assertStringContainsString('/product/phone-x</loc>', $xml);
        $this->assertStringContainsString('/category/phones</loc>', $xml);
        $this->assertStringContainsString('/about-us</loc>', $xml);

        // Draft products must not leak into the sitemap.
        $this->assertStringNotContainsString('draft-phone', $xml);

        // Homepage + 1 product + 1 category + 1 CMS page.
        $this->assertSame(4, substr_count($xml, '<url>'));
    }
}
