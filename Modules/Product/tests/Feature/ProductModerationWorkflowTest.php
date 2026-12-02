<?php

namespace Modules\Product\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Catalog\Models\Category;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductModerationEvent;
use Modules\Product\Services\ProductModerationService;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductModerationWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $vendorUser;

    private Vendor $vendor;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $vendorRole = Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);

        foreach (['products.view', 'products.edit', 'products.create', 'products.approve'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }

        $this->admin = User::factory()->create(['status' => 'active']);
        $this->admin->assignRole($adminRole);

        $this->vendorUser = User::factory()->create(['status' => 'active']);
        $this->vendorUser->assignRole($vendorRole);

        $this->vendor = Vendor::factory()->create([
            'user_id' => $this->vendorUser->id,
            'status' => 'active',
        ]);

        $this->category = Category::create([
            'name' => 'Electronics',
            'slug' => 'electronics-'.Str::random(5),
        ]);
    }

    private function makeProduct(array $attributes = []): Product
    {
        return Product::create(array_merge([
            'vendor_id' => $this->vendor->id,
            'category_id' => $this->category->id,
            'name' => 'Moderated Widget',
            'slug' => 'moderated-widget-'.Str::random(6),
            'sku' => 'MW-'.Str::random(6),
            'type' => 'simple',
            'price' => 100,
            'stock_quantity' => 5,
            'stock_status' => 'in_stock',
            'status' => Product::STATUS_DRAFT,
        ], $attributes));
    }

    private function withImage(Product $product): Product
    {
        $product->forceFill(['thumbnail' => 'products/thumbnails/widget.jpg'])->save();

        return $product->fresh();
    }

    public function test_vendor_creation_without_an_image_is_refused_and_kept_as_draft(): void
    {
        $response = $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson('/api/v1/vendor/products', [
                'name' => 'Unfinished Listing',
                'price' => 100,
                'category_uuid' => $this->category->uuid,
                'submit' => true,
            ]);

        $response->assertStatus(422);

        $this->assertDatabaseHas('products', [
            'name' => 'Unfinished Listing',
            'vendor_id' => $this->vendor->id,
            'status' => Product::STATUS_DRAFT,
        ]);
    }

    public function test_vendor_can_submit_a_complete_draft_into_the_review_queue(): void
    {
        $product = $this->withImage($this->makeProduct());

        $response = $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/products/{$product->uuid}/submit");

        $response->assertOk()->assertJsonPath('data.status', Product::STATUS_PENDING_REVIEW);

        $product->refresh();
        $this->assertEquals(Product::STATUS_PENDING_REVIEW, $product->status);
        $this->assertNotNull($product->submitted_at);
        $this->assertDatabaseHas('product_moderation_events', [
            'product_id' => $product->id,
            'from_status' => Product::STATUS_DRAFT,
            'to_status' => Product::STATUS_PENDING_REVIEW,
            'actor_type' => 'vendor',
        ]);
    }

    public function test_admin_queue_lists_pending_submissions_only(): void
    {
        $pending = $this->withImage($this->makeProduct(['status' => Product::STATUS_PENDING_REVIEW, 'submitted_at' => now()]));
        $draft = $this->makeProduct(['name' => 'Still Draft']);

        $response = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/admin/products/moderation');

        $response->assertOk();

        $uuids = collect($response->json('data'))->pluck('uuid')->all();

        $this->assertContains($pending->uuid, $uuids);
        $this->assertNotContains($draft->uuid, $uuids);
    }

    public function test_admin_approval_publishes_the_product(): void
    {
        $product = $this->withImage($this->makeProduct([
            'status' => Product::STATUS_PENDING_REVIEW,
            'submitted_at' => now(),
        ]));

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/products/{$product->uuid}/approve");

        $response->assertOk()->assertJsonPath('data.status', Product::STATUS_ACTIVE);

        $product->refresh();
        $this->assertEquals(Product::STATUS_ACTIVE, $product->status);
        $this->assertNotNull($product->published_at);
        $this->assertNotNull($product->reviewed_at);
    }

    public function test_approving_a_product_that_was_never_submitted_is_rejected(): void
    {
        $product = $this->makeProduct();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/products/{$product->uuid}/approve")
            ->assertStatus(422);

        $this->assertEquals(Product::STATUS_DRAFT, $product->fresh()->status);
    }

    public function test_rejection_requires_a_reason_and_is_visible_to_the_vendor(): void
    {
        $product = $this->withImage($this->makeProduct([
            'status' => Product::STATUS_PENDING_REVIEW,
            'submitted_at' => now(),
        ]));

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/products/{$product->uuid}/reject", ['reason' => 'no'])
            ->assertStatus(422);

        $reason = 'Images are watermarked and the description makes medical claims.';

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/products/{$product->uuid}/reject", ['reason' => $reason])
            ->assertOk()
            ->assertJsonPath('data.status', Product::STATUS_REJECTED)
            ->assertJsonPath('data.rejection_reason', $reason);

        $this->assertEquals($reason, $product->fresh()->rejection_reason);
    }

    public function test_import_cannot_produce_an_active_product(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/products/import', [
                'products' => [
                    [
                        'name' => 'Imported Lamp',
                        'sku' => 'IMP-001',
                        'price' => 199,
                        'stock_quantity' => 4,
                        'status' => 'active',
                        'category' => $this->category->name,
                    ],
                    [
                        'name' => 'Imported Chair',
                        'sku' => 'IMP-002',
                        'price' => 89,
                        'status' => 'active',
                        'is_featured' => true,
                    ],
                ],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.errors', []);

        $this->assertDatabaseMissing('products', ['status' => Product::STATUS_ACTIVE]);

        $activeIds = Product::active()->pluck('id')->all();

        foreach (['IMP-001', 'IMP-002'] as $sku) {
            $product = Product::where('sku', $sku)->firstOrFail();

            $this->assertSame(Product::STATUS_DRAFT, $product->status, "{$sku} must be imported as a draft");
            $this->assertNull($product->published_at);
            $this->assertNull($product->submitted_at);
            $this->assertNotContains($product->id, $activeIds);
        }

        $this->assertSame($this->category->id, Product::where('sku', 'IMP-001')->value('category_id'));
    }

    public function test_an_imported_product_stays_off_the_storefront_until_an_admin_approves_it(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/products/import', [
                'products' => [[
                    'name' => 'Imported Bookshelf',
                    'sku' => 'IMP-003',
                    'price' => 450,
                    'status' => 'active',
                ]],
            ])
            ->assertOk();

        $product = Product::where('sku', 'IMP-003')->firstOrFail();

        $this->assertSame(Product::STATUS_DRAFT, $product->status);
        $this->assertNotContains($product->id, Product::active()->pluck('id')->all());
        $this->getJson("/api/v1/products/{$product->slug}")->assertNotFound();

        // It cannot be approved straight from draft — it must enter the queue first.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/products/{$product->uuid}/approve")
            ->assertStatus(422);

        $this->assertSame(Product::STATUS_DRAFT, $product->fresh()->status);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/admin/products/{$product->uuid}/status", ['status' => Product::STATUS_PENDING_REVIEW])
            ->assertOk()
            ->assertJsonPath('data.status', Product::STATUS_PENDING_REVIEW);

        // Still not live while it sits in review.
        $this->assertNotContains($product->id, Product::active()->pluck('id')->all());

        // Admin approval is the only thing that can make it live.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/products/{$product->uuid}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', Product::STATUS_ACTIVE);

        $this->assertContains($product->id, Product::active()->pluck('id')->all());
    }

    public function test_admin_bulk_submit_queues_eligible_drafts_and_reports_partial_failures(): void
    {
        $ready = $this->withImage($this->makeProduct(['name' => 'Ready Import', 'status' => Product::STATUS_DRAFT]));
        $noImage = $this->makeProduct(['name' => 'No Image Import', 'status' => Product::STATUS_DRAFT]);
        $live = $this->withImage($this->makeProduct(['name' => 'Already Live', 'status' => Product::STATUS_ACTIVE]));
        $unknownUuid = (string) Str::uuid();

        $response = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/products/submit-for-review', [
                'uuids' => [$ready->uuid, $noImage->uuid, $live->uuid, $unknownUuid],
            ]);

        $response->assertOk()
            ->assertJsonPath('data.submitted', 1)
            ->assertJsonPath('data.skipped', 3);

        $this->assertSame(Product::STATUS_PENDING_REVIEW, $ready->fresh()->status);
        $this->assertNotNull($ready->fresh()->submitted_at);

        // The incomplete row is untouched, not half-submitted.
        $this->assertSame(Product::STATUS_DRAFT, $noImage->fresh()->status);
        $this->assertNull($noImage->fresh()->submitted_at);

        // The live row is left alone rather than demoted or re-queued.
        $this->assertSame(Product::STATUS_ACTIVE, $live->fresh()->status);

        $results = collect($response->json('data.results'))->keyBy('uuid');

        $this->assertTrue($results[$ready->uuid]['submitted']);
        $this->assertStringContainsString('image', strtolower($results[$noImage->uuid]['message']));
        $this->assertStringContainsString('already active', strtolower($results[$live->uuid]['message']));
        $this->assertSame('Product not found.', $results[$unknownUuid]['message']);

        // Queued is not live: the batch still has to be approved.
        $this->assertNotContains($ready->id, Product::active()->pluck('id')->all());

        $this->assertDatabaseHas('product_moderation_events', [
            'product_id' => $ready->id,
            'to_status' => Product::STATUS_PENDING_REVIEW,
            'actor_id' => $this->admin->id,
        ]);
    }

    public function test_bulk_submit_rejects_an_empty_selection(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/admin/products/submit-for-review', ['uuids' => []])
            ->assertStatus(422);
    }

    public function test_vendor_product_list_exposes_the_rejection_reason(): void
    {
        $reason = 'Thumbnail is too dark and the description is missing the lamp dimensions.';

        $this->withImage($this->makeProduct([
            'status' => Product::STATUS_REJECTED,
            'rejection_reason' => $reason,
        ]));

        $this->actingAs($this->vendorUser, 'sanctum')
            ->getJson('/api/v1/vendor/products?status=rejected')
            ->assertOk()
            ->assertJsonPath('data.0.status', Product::STATUS_REJECTED)
            ->assertJsonPath('data.0.rejection_reason', $reason);
    }

    public function test_vendor_can_resubmit_a_rejected_product_and_the_reason_is_cleared(): void
    {
        $product = $this->withImage($this->makeProduct([
            'status' => Product::STATUS_REJECTED,
            'rejection_reason' => 'Missing specifications.',
        ]));

        $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/products/{$product->uuid}/submit")
            ->assertOk()
            ->assertJsonPath('data.status', Product::STATUS_PENDING_REVIEW);

        $this->assertNull($product->fresh()->rejection_reason);
    }

    public function test_content_edit_on_a_live_product_sends_it_back_for_review(): void
    {
        $product = $this->withImage($this->makeProduct(['status' => Product::STATUS_ACTIVE]));

        $this->actingAs($this->vendorUser, 'sanctum')
            ->putJson("/api/v1/vendor/products/{$product->uuid}", ['name' => 'Completely New Name'])
            ->assertOk()
            ->assertJsonPath('data.status', Product::STATUS_PENDING_REVIEW);

        $this->assertDatabaseHas('product_moderation_events', [
            'product_id' => $product->id,
            'from_status' => Product::STATUS_ACTIVE,
            'to_status' => Product::STATUS_PENDING_REVIEW,
        ]);
    }

    public function test_price_only_edit_on_a_live_product_keeps_it_live(): void
    {
        $product = $this->withImage($this->makeProduct(['status' => Product::STATUS_ACTIVE]));

        $this->actingAs($this->vendorUser, 'sanctum')
            ->putJson("/api/v1/vendor/products/{$product->uuid}", ['price' => 175])
            ->assertOk();

        $this->assertEquals(Product::STATUS_ACTIVE, $product->fresh()->status);
        $this->assertEquals(175.0, (float) $product->fresh()->price);
    }

    public function test_vendor_cannot_submit_another_vendors_product(): void
    {
        $otherVendorUser = User::factory()->create(['status' => 'active']);
        $otherVendor = Vendor::factory()->create(['user_id' => $otherVendorUser->id, 'status' => 'active']);
        $product = $this->withImage($this->makeProduct(['vendor_id' => $otherVendor->id]));

        $this->actingAs($this->vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/products/{$product->uuid}/submit")
            ->assertStatus(403);

        $this->assertEquals(Product::STATUS_DRAFT, $product->fresh()->status);
    }

    public function test_state_machine_rejects_illegal_transitions(): void
    {
        $service = app(ProductModerationService::class);

        $this->assertFalse($service->canTransition(Product::STATUS_DRAFT, Product::STATUS_ACTIVE));
        $this->assertFalse($service->canTransition(Product::STATUS_REJECTED, Product::STATUS_ACTIVE));
        $this->assertTrue($service->canTransition(Product::STATUS_PENDING_REVIEW, Product::STATUS_ACTIVE));
        $this->assertTrue($service->canTransition(Product::STATUS_ACTIVE, Product::STATUS_PENDING_REVIEW));

        $this->assertEquals(0, ProductModerationEvent::count());
    }
}
