<?php

namespace Modules\Vendor\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class VendorResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'               => $this->id,
            'uuid'             => $this->uuid,
            'user_id'          => $this->user_id,
            'shop_name'        => $this->shop_name,
            'slug'             => $this->slug,
            'email'            => $this->email,
            'phone'            => $this->phone,
            'description'      => $this->description,
            'logo_url'         => $this->logo_url,
            'banner_url'       => $this->banner_url,
            'status'           => $this->status,
            'commission_rate'  => (float) $this->commission_rate,
            'commission_type'  => $this->commission_type,
            'wallet_balance'   => (float) $this->wallet_balance,
            'total_earned'     => (float) $this->total_earned,
            'total_withdrawn'  => (float) $this->total_withdrawn,
            'is_active'        => $this->is_active,
            'is_pending'       => $this->is_pending,
            'products_count'   => $this->when(isset($this->products_count), (int) $this->products_count),
            'followers_count'  => (int) ($this->followers_count ?? 0),
            'total_orders'     => $this->when(isset($this->total_orders), (int) $this->total_orders),
            'products'         => $this->when(
                $this->resource->getAttribute('store_products') !== null,
                fn () => collect($this->resource->getAttribute('store_products'))->map(function ($product) {
                    $isVariable = $product->type === 'variable';
                    $stock = $isVariable
                        ? (int) ($product->total_stock ?: $product->total_variant_stock)
                        : (int) $product->stock_quantity;

                    return [
                        'id'             => $product->id,
                        'uuid'           => $product->uuid,
                        'name'           => $product->name,
                        'slug'           => $product->slug,
                        'sku'            => $product->sku,
                        'type'           => $product->type,
                        'status'         => $product->status,
                        'thumbnail'      => $product->thumbnail_url,
                        'thumbnail_url'  => $product->thumbnail_url,
                        'price'          => $isVariable ? (float) ($product->min_variant_price ?? 0) : (float) $product->current_price,
                        'current_price'  => $isVariable ? (float) ($product->min_variant_price ?? 0) : (float) $product->current_price,
                        'price_range'    => $isVariable ? [
                            'min' => $product->min_variant_price,
                            'max' => $product->max_variant_price,
                        ] : null,
                        'stock'          => $stock,
                        'stock_quantity' => $stock,
                        'is_in_stock'    => $stock > 0,
                        'total_sold'     => (int) ($product->total_sold ?? 0),
                        'category_name'  => $product->relationLoaded('category') ? $product->category?->name : null,
                        'brand_name'     => $product->relationLoaded('brand') ? $product->brand?->name : null,
                    ];
                })->values()
            ),
            'approved_at'      => $this->approved_at,
            'rejection_reason' => $this->rejection_reason,
            'profile'          => $this->whenLoaded('profile', fn() => VendorProfileResource::make($this->profile)),
            'addresses'        => VendorAddressResource::collection($this->whenLoaded('addresses')),
            'bank_accounts'    => VendorBankAccountResource::collection($this->whenLoaded('bankAccounts')),
            'documents'        => VendorDocumentResource::collection($this->whenLoaded('documents')),
            'staff'            => VendorStaffResource::collection($this->whenLoaded('staff')),
            'user'             => $this->whenLoaded('user', fn() => [
                'uuid'  => $this->user?->uuid,
                'name'  => $this->user->name,
                'email' => $this->user->email,
                'phone' => $this->user->phone,
            ]),
            'created_at'       => $this->created_at,
            'updated_at'       => $this->updated_at,
        ];
    }
}
