<?php

namespace Modules\Product\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class ProductQuestionResource extends JsonResource
{
    public function toArray($request): array
    {
        $product = $this->whenLoaded('product');
        $vendor = $this->whenLoaded('vendor');
        $user = $this->whenLoaded('user');
        $answeredBy = $this->whenLoaded('answeredBy');

        $waitingSeconds = $this->status === 'pending' && $this->created_at
            ? max(0, (int) $this->created_at->diffInSeconds(now()))
            : null;

        return [
            'uuid'             => $this->uuid,
            'question'         => $this->question,
            'answer'           => $this->answer,
            'status'           => $this->status,
            'is_public'        => (bool) $this->is_public,
            'helpful_count'    => (int) $this->helpful_count,
            'asker_name'       => $user?->name ?? $this->asker_name ?? 'Customer',
            'answered_by_role' => $this->answered_by_role, // vendor | admin | null
            'answered_by_name' => $this->answered_by_role === 'vendor'
                ? ($vendor?->shop_name ?? 'Verified Seller')
                : ($this->answered_by_role === 'admin'
                    ? ($answeredBy?->name ? "{$answeredBy->name} (Platform Support)" : config('ecommerce.store_name', 'Z-SHOP') . ' Support')
                    : null),
            'is_seller_answer' => $this->answered_by_role === 'vendor',
            'is_admin_fallback'=> $this->answered_by_role === 'admin' && $this->vendor_id !== null,
            'response_seconds' => $this->response_seconds !== null ? (int) $this->response_seconds : null,
            'waiting_seconds'  => $waitingSeconds,
            'is_overdue_24h'   => $waitingSeconds !== null && $waitingSeconds > 86400,
            'answered_at'      => $this->answered_at?->toIso8601String(),
            'created_at'       => $this->created_at?->toIso8601String(),

            'user' => $this->when($this->relationLoaded('user') && $this->user, fn () => [
                'uuid'       => $this->user->uuid,
                'name'       => $this->user->name,
                'email'      => $this->user->email ?? null,
                'phone'      => $this->user->phone ?? null,
                'avatar_url' => $this->user->avatar_url ?? null,
            ]),
            'product' => $this->when($this->relationLoaded('product') && $this->product, fn () => [
                'uuid'          => $this->product->uuid,
                'name'          => $this->product->name,
                'slug'          => $this->product->slug,
                'sku'           => $this->product->sku,
                'thumbnail_url' => $this->product->thumbnail_url,
                'owner_type'    => $this->product->vendor_id ? 'vendor' : 'platform',
            ]),
            'vendor' => $this->when($this->relationLoaded('vendor') && $this->vendor, fn () => [
                'uuid'      => $this->vendor->uuid,
                'shop_name' => $this->vendor->shop_name,
                'slug'      => $this->vendor->slug,
            ]),
        ];
    }
}
