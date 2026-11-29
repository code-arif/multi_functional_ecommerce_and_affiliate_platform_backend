<?php

namespace Modules\Product\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Notifications\ProductQuestionAnsweredNotification;
use Modules\Notifications\Notifications\ProductQuestionAskedNotification;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductQuestion;
use Modules\Vendor\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductQuestionAnswerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'moderator', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'vendor', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);

        foreach (['products.view', 'products.edit', 'products.delete'] as $perm) {
            $adminRole->givePermissionTo(Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']));
        }
    }

    public function test_customer_asks_vendor_answers_and_sla_timing_is_recorded(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole('admin');

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');
        $vendor = Vendor::factory()->create([
            'user_id'   => $vendorUser->id,
            'shop_name' => 'VoltStore Official',
            'status'    => 'active',
        ]);

        $otherVendorUser = User::factory()->create(['status' => 'active']);
        $otherVendorUser->assignRole('vendor');
        Vendor::factory()->create(['user_id' => $otherVendorUser->id, 'status' => 'active']);

        $customer = User::factory()->create(['status' => 'active', 'name' => 'Rafi Customer']);
        $customer->assignRole('customer');

        $product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'name'      => 'Anker GaN 65W Charger',
            'slug'      => 'anker-gan-65w-charger',
            'status'    => 'active',
        ]);

        // 1. Customer submits question -> vendor and admin receive notification
        $askRes = $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/products/{$product->slug}/questions", [
                'question' => 'Does this support USB-C PD 3.0 fast charging for MacBook Air?',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');

        $questionUuid = $askRes->json('data.uuid');
        Notification::assertSentTo($vendorUser, ProductQuestionAskedNotification::class);
        Notification::assertSentTo($admin, ProductQuestionAskedNotification::class);

        // 2. Other vendor cannot answer this product's question
        $this->actingAs($otherVendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/questions/{$questionUuid}/answer", [
                'answer' => 'Unauthorized answer',
            ])
            ->assertForbidden();

        // Backdate question slightly to test positive response_seconds computation
        $questionModel = ProductQuestion::where('uuid', $questionUuid)->firstOrFail();
        $questionModel->forceFill(['created_at' => now()->subMinutes(15)])->saveQuietly();

        // 3. Owning vendor answers -> response_seconds recorded & customer notified
        Notification::fake();
        $this->actingAs($vendorUser, 'sanctum')
            ->postJson("/api/v1/vendor/questions/{$questionUuid}/answer", [
                'answer' => 'Yes, all USB-C ports support full 65W PD 3.0 fast charging.',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'answered')
            ->assertJsonPath('data.answered_by_role', 'vendor')
            ->assertJsonPath('data.is_seller_answer', true);

        Notification::assertSentTo($customer, ProductQuestionAnsweredNotification::class);
        $this->assertGreaterThanOrEqual(850, (int) $questionModel->fresh()->response_seconds);

        // 4. Storefront public endpoint shows answered question + deduplicated helpful vote
        $this->getJson("/api/v1/products/{$product->slug}/questions")
            ->assertOk()
            ->assertJsonPath('summary.total', 1)
            ->assertJsonPath('summary.answered', 1)
            ->assertJsonPath('summary.pending', 0);

        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/product-questions/{$questionUuid}/helpful")
            ->assertOk()
            ->assertJsonPath('data.voted', true)
            ->assertJsonPath('data.helpful_count', 1);

        $this->actingAs($customer, 'sanctum')
            ->postJson("/api/v1/product-questions/{$questionUuid}/helpful")
            ->assertOk()
            ->assertJsonPath('data.voted', false)
            ->assertJsonPath('data.helpful_count', 1);
    }

    public function test_admin_monitors_sla_timing_ratios_and_gives_fallback_answer(): void
    {
        Notification::fake();

        $admin = User::factory()->create(['status' => 'active', 'name' => 'Support Lead']);
        $admin->assignRole('admin');

        $vendorUser = User::factory()->create(['status' => 'active']);
        $vendorUser->assignRole('vendor');
        $vendor = Vendor::factory()->create([
            'user_id'   => $vendorUser->id,
            'shop_name' => 'SlowVendor Shop',
            'status'    => 'active',
        ]);

        $customer = User::factory()->create(['status' => 'active', 'name' => 'Farhan Buyer']);
        $customer->assignRole('customer');

        $product = Product::factory()->create([
            'vendor_id' => $vendor->id,
            'name'      => 'Studio Mic USB',
            'status'    => 'active',
        ]);

        // Unanswered overdue (> 24h) question waiting on vendor
        $overdueQ = ProductQuestion::create([
            'product_id' => $product->id,
            'vendor_id'  => $vendor->id,
            'user_id'    => $customer->id,
            'asker_name' => 'Farhan Buyer',
            'question'   => 'Is a shock mount included inside the retail box?',
            'status'     => 'pending',
            'is_public'  => true,
        ]);
        $overdueQ->forceFill(['created_at' => now()->subHours(30)])->saveQuietly();

        // Fast vendor-answered question (under 1h)
        ProductQuestion::create([
            'product_id'       => $product->id,
            'vendor_id'        => $vendor->id,
            'user_id'          => $customer->id,
            'asker_name'       => 'Farhan Buyer',
            'question'         => 'Compatible with Windows 11?',
            'answer'           => 'Yes, plug and play on Windows 11 and macOS.',
            'answered_by'      => $vendorUser->id,
            'answered_by_role' => 'vendor',
            'answered_at'      => now(),
            'response_seconds' => 1200,
            'status'           => 'answered',
            'is_public'        => true,
        ]);

        // 1. Admin Monitor returns SLA timing ratios & vendor overdue queue
        $monitorRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/questions')
            ->assertOk()
            ->assertJsonPath('summary.total_questions', 2)
            ->assertJsonPath('summary.answered_count', 1)
            ->assertJsonPath('summary.pending_count', 1)
            ->assertJsonPath('summary.overdue_pending_24h', 1)
            ->assertJsonPath('summary.vendor_answered_count', 1)
            ->assertJsonPath('summary.admin_fallback_count', 0)
            ->assertJsonPath('summary.timing_ratios.under_1h.count', 1)
            ->assertJsonPath('vendor_sla.0.overdue_count', 1);

        $this->assertEquals(50.0, (float) $monitorRes->json('summary.answer_rate_pct'));

        // 2. Admin gives fallback answer on overdue vendor question
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/questions/{$overdueQ->uuid}/answer", [
                'answer' => 'Confirmed from manufacturer spec sheet: a desktop shock mount is included.',
            ])
            ->assertOk()
            ->assertJsonPath('data.answered_by_role', 'admin')
            ->assertJsonPath('data.is_admin_fallback', true)
            ->assertJsonPath('data.status', 'answered');

        Notification::assertSentTo($customer, ProductQuestionAnsweredNotification::class);

        // 3. Re-checking SLA ratios reflects 100% answered, 50% vendor vs 50% admin fallback
        $updatedMonitor = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/questions')
            ->assertOk()
            ->assertJsonPath('summary.overdue_pending_24h', 0)
            ->assertJsonPath('summary.vendor_answered_count', 1)
            ->assertJsonPath('summary.admin_fallback_count', 1);

        $this->assertEquals(100.0, (float) $updatedMonitor->json('summary.answer_rate_pct'));
        $this->assertEquals(50.0, (float) $updatedMonitor->json('summary.vendor_answer_ratio_pct'));
        $this->assertEquals(50.0, (float) $updatedMonitor->json('summary.admin_fallback_ratio_pct'));

        // 4. Admin can hide and delete spam/moderated question
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/questions/{$overdueQ->uuid}/visibility", ['is_public' => false])
            ->assertOk()
            ->assertJsonPath('data.status', 'hidden');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/questions/{$overdueQ->uuid}")
            ->assertOk();

        $this->assertSoftDeleted('product_questions', ['uuid' => $overdueQ->uuid]);
    }
}
