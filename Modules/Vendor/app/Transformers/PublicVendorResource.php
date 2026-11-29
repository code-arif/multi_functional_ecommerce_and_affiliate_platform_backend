<?php

namespace Modules\Vendor\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;

class PublicVendorResource extends JsonResource
{
    public function toArray($request): array
    {
        $defaultAddress = $this->relationLoaded('addresses')
            ? ($this->addresses->firstWhere('is_default', true) ?? $this->addresses->first())
            : null;

        $city = $defaultAddress?->city;
        $country = $defaultAddress?->country;
        $publicLocation = collect([$city, $country])->filter()->implode(', ');

        $hasVerifiedDoc = $this->relationLoaded('documents')
            ? $this->documents->contains(fn($d) => $d->status === 'verified')
            : false;

        $isVerified = !is_null($this->approved_at) || $hasVerifiedDoc;

        return [
            'uuid'           => $this->uuid,
            'shop_name'      => $this->shop_name,
            'slug'           => $this->slug,
            'description'    => $this->description,
            'logo_url'       => $this->logo_url,
            'banner_url'     => $this->banner_url,
            'is_verified'    => $isVerified,
            'is_featured'    => (bool) ($this->profile?->is_featured ?? false),
            'location'       => $publicLocation ?: null,
            'website'        => $this->profile?->website,
            'socials'        => [
                'facebook'  => $this->profile?->social_facebook,
                'instagram' => $this->profile?->social_instagram,
                'youtube'   => $this->profile?->social_youtube,
            ],
            'policies'       => [
                'return_policy'   => $this->profile?->return_policy,
                'shipping_policy' => $this->profile?->shipping_policy,
            ],
            'products_count'  => (int) ($this->getAttribute('storefront_products_count') ?? $this->products_count ?? 0),
            'followers_count' => (int) ($this->followers_count ?? 0),
            'is_following'    => (bool) ($this->getAttribute('is_following_by_viewer') ?? false),
            'average_rating'  => round((float) ($this->getAttribute('storefront_average_rating') ?? 0), 2),
            'total_reviews'   => (int) ($this->getAttribute('storefront_total_reviews') ?? 0),
            'joined_at'       => ($this->approved_at ?? $this->created_at)?->toDateString(),
        ];
    }
}
