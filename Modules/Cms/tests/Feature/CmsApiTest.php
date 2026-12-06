<?php

namespace Modules\Cms\Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Cms\Models\Banner;
use Modules\Cms\Models\CmsBlock;
use Modules\Cms\Models\CmsMenu;
use Modules\Cms\Models\CmsPage;
use Modules\RBAC\Database\Seeders\RBACSeeder;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class CmsApiTest extends TestCase
{
    use RefreshDatabase;

    private CmsPage $publishedPage;
    private CmsBlock $block;
    private CmsMenu $menu;

    protected function setUp(): void
    {
        parent::setUp();

        $this->publishedPage = CmsPage::create([
            'title'       => 'About Us',
            'slug'        => 'about-us',
            'content'     => 'About our company',
            'excerpt'     => 'Learn about us',
            'is_published' => true,
            'published_at' => now()->subDay(),
            'order'       => 1,
        ]);

        CmsPage::create([
            'title'       => 'Draft Page',
            'slug'        => 'draft',
            'content'     => 'Not published',
            'is_published' => false,
            'order'       => 2,
        ]);

        $this->block = CmsBlock::create([
            'name'      => 'Footer About',
            'slug'      => 'footer-about',
            'type'      => 'html',
            'content'   => '<p>About us footer content</p>',
            'is_active' => true,
            'order'     => 1,
        ]);

        $this->menu = CmsMenu::create([
            'name'     => 'Main Header',
            'slug'     => 'main-header',
            'location' => 'header',
            'items'    => [
                ['label' => 'Home', 'url' => '/', 'children' => []],
                ['label' => 'Shop', 'url' => '/shop', 'children' => []],
            ],
            'is_active' => true,
        ]);
    }

        public function test_public_can_list_published_pages(): void
    {
        $response = $this->getJson('/api/v1/cms/pages');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'about-us');
    }

        public function test_public_can_view_page(): void
    {
        $response = $this->getJson('/api/v1/cms/pages/about-us');

        $response->assertOk()
            ->assertJsonPath('data.title', 'About Us')
            ->assertJsonPath('data.slug', 'about-us');
    }

        public function test_public_cannot_view_draft_page(): void
    {
        $response = $this->getJson('/api/v1/cms/pages/draft');

        $response->assertStatus(404);
    }

        public function test_public_can_list_active_blocks(): void
    {
        $response = $this->getJson('/api/v1/cms/blocks');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', 'footer-about');
    }

        public function test_public_can_view_block_by_slug(): void
    {
        $response = $this->getJson('/api/v1/cms/blocks/footer-about');

        $response->assertOk()
            ->assertJsonPath('data.type', 'html');
    }

        public function test_public_can_list_menus(): void
    {
        $response = $this->getJson('/api/v1/cms/menus');

        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

        public function test_public_can_view_menu_by_location(): void
    {
        $response = $this->getJson('/api/v1/cms/menus/header');

        $response->assertOk()
            ->assertJsonPath('data.location', 'header')
            ->assertJsonCount(2, 'data.items');
    }

        public function test_public_returns_404_for_nonexistent_block(): void
    {
        $response = $this->getJson('/api/v1/cms/blocks/nonexistent');

        $response->assertStatus(404);
    }

        public function test_public_returns_404_for_nonexistent_menu_location(): void
    {
        $response = $this->getJson('/api/v1/cms/menus/nonexistent');

        $response->assertStatus(404);
    }

        public function test_public_can_view_homepage(): void
    {
        Banner::create([
            'title'      => 'Hero Drone Deal',
            'subtitle'   => 'Save big today',
            'badge'      => 'Exclusive Deal',
            'image'      => 'https://example.com/hero.jpg',
            'link'       => '/shop',
            'position'   => 'hero_slider',
            'sort_order' => 1,
            'is_active'  => true,
        ]);

        $response = $this->getJson('/api/v1/cms/homepage');

        $response->assertOk()
            ->assertJsonStructure(['data' => ['seo', 'hero_banners', 'banners', 'settings']])
            ->assertJsonCount(1, 'data.hero_banners')
            ->assertJsonPath('data.banners.hero_slider.0.title', 'Hero Drone Deal');
    }

        public function test_public_can_fetch_active_banners_by_position_and_filters_inactive_or_expired(): void
    {
        Banner::create([
            'title'      => 'Active Mid Banner',
            'image'      => 'https://example.com/mid.jpg',
            'position'   => 'homepage_middle',
            'sort_order' => 1,
            'is_active'  => true,
        ]);

        Banner::create([
            'title'      => 'Expired Mid Banner',
            'image'      => 'https://example.com/expired.jpg',
            'position'   => 'homepage_middle',
            'sort_order' => 2,
            'is_active'  => true,
            'ends_at'    => now()->subDay(),
        ]);

        Banner::create([
            'title'      => 'Inactive Mid Banner',
            'image'      => 'https://example.com/inactive.jpg',
            'position'   => 'homepage_middle',
            'sort_order' => 3,
            'is_active'  => false,
        ]);

        $response = $this->getJson('/api/v1/cms/banners/homepage_middle');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Active Mid Banner');
    }

        public function test_admin_can_manage_banners(): void
    {
        Storage::fake('public');

        $this->seed(RBACSeeder::class);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $file = UploadedFile::fake()->image('hero.jpg', 1200, 450);

        $createResponse = $this->actingAs($admin)->post('/api/v1/admin/banners', [
            'title'       => 'Summer Electronics Sale',
            'subtitle'    => 'Up to 30% off selected laptops',
            'badge'       => 'Hot Offer',
            'price_note'  => 'Starting at $499',
            'position'    => 'home_top_left',
            'link'        => '/shop?category=laptops',
            'button_text' => 'Shop Now',
            'sort_order'  => 1,
            'is_active'   => true,
            'image'       => $file,
        ]);

        $createResponse->assertCreated()
            ->assertJsonPath('data.position', 'home_top_left');

        $bannerId = $createResponse->json('data.id');
        $bannerUuid = $createResponse->json('data.uuid');

        $this->actingAs($admin)
            ->post("/api/v1/admin/banners/{$bannerUuid}?_method=PUT", [
                'title' => 'Summer Electronics Flash Sale',
            ])
            ->assertOk()
            ->assertJsonPath('data.title', 'Summer Electronics Flash Sale');

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/banners/{$bannerId}/toggle")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->actingAs($admin)
            ->postJson('/api/v1/admin/banners/bulk-status', [
                'ids'       => [$bannerUuid],
                'is_active' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_count', 1)
            ->assertJsonPath('data.is_active', true);

        $this->actingAs($admin)
            ->deleteJson("/api/v1/admin/banners/{$bannerUuid}")
            ->assertOk();
    }

        public function test_public_can_view_settings(): void
    {
        $response = $this->getJson('/api/v1/cms/settings');

        $response->assertOk();
    }
}
