<?php

namespace Modules\Product\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductModerationEvent;
use Throwable;

/**
 * Single source of truth for the product moderation state machine.
 *
 * draft ──submit──> pending_review ──approve──> active ──pause──> inactive
 *                         │  ▲                     │                 │
 *                    reject│  │submit               │content edit     │submit
 *                         ▼  │                     ▼                 │
 *                      rejected ────────────────────────────────> pending_review
 *
 * Price and stock edits never change state, so vendors can reprice a live product
 * without waiting for review.
 */
class ProductModerationService
{
    public const DRAFT = 'draft';

    public const PENDING_REVIEW = 'pending_review';

    public const ACTIVE = 'active';

    public const REJECTED = 'rejected';

    public const INACTIVE = 'inactive';

    public const STATUSES = [
        self::DRAFT,
        self::PENDING_REVIEW,
        self::ACTIVE,
        self::REJECTED,
        self::INACTIVE,
    ];

    /** @var array<string, array<int, string>> */
    private const TRANSITIONS = [
        self::DRAFT => [self::PENDING_REVIEW],
        self::REJECTED => [self::PENDING_REVIEW],
        // `inactive` is both "vendor paused" and the legacy bucket, so it can re-enter review
        // or be reactivated by an admin.
        self::INACTIVE => [self::PENDING_REVIEW, self::ACTIVE, self::DRAFT],
        self::PENDING_REVIEW => [self::ACTIVE, self::REJECTED, self::DRAFT],
        self::ACTIVE => [self::INACTIVE, self::PENDING_REVIEW],
    ];

    public function __construct(private ProductService $productService) {}

    /**
     * Admin-only escape hatches: an admin reviewing the catalogue may publish a draft or
     * override a rejection. Vendors can never take these edges, because vendor actions
     * (submit/withdraw/pause) always target a fixed status through the strict table.
     *
     * @var array<string, array<int, string>>
     */
    private const ADMIN_OVERRIDES = [
        self::DRAFT => [self::ACTIVE],
        self::REJECTED => [self::ACTIVE],
    ];

    public function canTransition(string $from, string $to, bool $adminOverride = false): bool
    {
        if ($adminOverride && in_array($to, self::ADMIN_OVERRIDES[$from] ?? [], true)) {
            return true;
        }

        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /** @return array<int, string> */
    public function allowedTransitions(string $from): array
    {
        return self::TRANSITIONS[$from] ?? [];
    }

    /**
     * Vendor-facing submission. Validates listing completeness before queueing.
     */
    public function submit(Product $product, User $actor): Product
    {
        $missing = $this->missingRequirements($product);

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'product' => array_values($missing),
            ]);
        }

        return $this->transition($product, self::PENDING_REVIEW, $actor, 'vendor', 'Submitted for review.');
    }

    public function approve(Product $product, User $admin): Product
    {
        return $this->transition($product, self::ACTIVE, $admin, 'admin', 'Approved.');
    }

    public function reject(Product $product, User $admin, string $reason): Product
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('A rejection reason is required.');
        }

        return $this->transition($product, self::REJECTED, $admin, 'admin', $reason);
    }

    public function withdraw(Product $product, User $actor): Product
    {
        return $this->transition($product, self::DRAFT, $actor, 'vendor', 'Withdrawn from review.');
    }

    public function pause(Product $product, User $actor): Product
    {
        return $this->transition($product, self::INACTIVE, $actor, 'vendor', 'Paused by vendor.');
    }

    /**
     * Apply a validated transition, persist the audit event, and refresh caches/notifications.
     */
    public function transition(
        Product $product,
        string $to,
        ?User $actor,
        string $actorType,
        ?string $reason = null,
        array $meta = [],
        bool $adminOverride = false
    ): Product {
        if (! in_array($to, self::STATUSES, true)) {
            throw new InvalidArgumentException("Unknown product status '{$to}'.");
        }

        if (! $this->canTransition($product->status, $to, $adminOverride)) {
            throw new InvalidArgumentException(
                "A product cannot move from '{$product->status}' to '{$to}'."
            );
        }

        $from = $product->status;

        DB::transaction(function () use ($product, $from, $to, $actor, $actorType, $reason, $meta) {
            // ProductService owns cache invalidation and vendor notifications.
            $this->productService->updateStatus($product, $to, $reason);

            $extra = [];

            if ($to === self::PENDING_REVIEW) {
                $extra['submitted_at'] = now();
                $extra['rejection_reason'] = null;
            }

            if (in_array($to, [self::ACTIVE, self::REJECTED], true)) {
                $extra['reviewed_at'] = now();
                $extra['reviewed_by'] = $actor?->id;
            }

            if ($to === self::REJECTED) {
                $extra['rejection_reason'] = $reason;
            }

            if ($extra !== []) {
                $product->forceFill($extra)->save();
            }

            ProductModerationEvent::create([
                'product_id' => $product->id,
                'from_status' => $from,
                'to_status' => $to,
                'actor_id' => $actor?->id,
                'actor_type' => $actorType,
                'reason' => $reason,
                'meta' => $meta ?: null,
            ]);
        });

        return $product->fresh()->load([
            'images',
            'videos',
            'variants',
            'attributes.values',
            'category',
            'brand',
            'vendor',
            'creator',
            'updater',
        ]);
    }

    /**
     * Record the event for a product created straight into `pending_review`.
     */
    public function recordInitialSubmission(Product $product, User $actor): void
    {
        ProductModerationEvent::create([
            'product_id' => $product->id,
            'from_status' => null,
            'to_status' => self::PENDING_REVIEW,
            'actor_id' => $actor->id,
            'actor_type' => 'vendor',
            'reason' => 'Submitted for review.',
        ]);
    }

    /**
     * Minimum listing completeness required to enter the review queue.
     *
     * Deliberately short: per-category attribute requirements are a later phase and would
     * block the first sellers.
     *
     * @return array<string, string> field => message
     */
    /**
     * Queue a batch of listings for review. Every product is evaluated on its own
     * so one incomplete or ineligible row never blocks the rest of the batch.
     *
     * @param  iterable<Product>  $products
     * @return array<int, array{uuid: string, name: ?string, submitted: bool, status: ?string, message: string}>
     */
    public function bulkSubmitForReview(iterable $products, User $actor): array
    {
        $results = [];

        // Bulk submit only queues listings waiting for a first decision. A live or
        // already-queued product is never pulled back into review in bulk, even
        // though a targeted content edit could legally send it there.
        $eligible = [self::DRAFT, self::REJECTED];

        foreach ($products as $product) {
            $result = fn (bool $submitted, string $message) => [
                'uuid' => $product->uuid,
                'name' => $product->name,
                'submitted' => $submitted,
                'status' => $product->status,
                'message' => $message,
            ];

            if (! in_array($product->status, $eligible, true)
                || ! $this->canTransition($product->status, self::PENDING_REVIEW)) {
                $results[] = $result(false, "Already {$product->status} — nothing to submit.");

                continue;
            }

            $missing = $this->missingRequirements($product);

            if ($missing !== []) {
                $results[] = $result(false, 'Not submitted: '.implode(' ', $missing));

                continue;
            }

            try {
                $this->transition($product, self::PENDING_REVIEW, $actor, 'admin', 'Bulk submitted for review.');

                $results[] = [
                    'uuid' => $product->uuid,
                    'name' => $product->name,
                    'submitted' => true,
                    'status' => $product->fresh()->status,
                    'message' => 'Submitted for review.',
                ];
            } catch (Throwable $e) {
                $results[] = $result(false, $e->getMessage());
            }
        }

        return $results;
    }

    public function missingRequirements(Product $product): array
    {
        $missing = [];

        if (blank($product->name)) {
            $missing['name'] = 'A product name is required.';
        }

        if (blank($product->category_id)) {
            $missing['category_id'] = 'Select a category before submitting for review.';
        }

        if ($product->type !== 'variable' && (float) $product->price <= 0) {
            $missing['price'] = 'Set a selling price greater than zero.';
        }

        if (blank($product->thumbnail) && $product->images()->count() === 0) {
            $missing['thumbnail'] = 'Add at least one product image.';
        }

        return $missing;
    }
}
