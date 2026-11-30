<?php

namespace Modules\Cms\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class BannerResource extends JsonResource
{
    public function toArray($request): array
    {
        return [
            'id'               => $this->id,
            'uuid'             => $this->uuid,
            'title'            => $this->title,
            'subtitle'         => $this->subtitle,
            'description'      => $this->description,
            'badge'            => $this->badge,
            'price_note'       => $this->price_note,
            'image'            => $this->image,
            'image_url'        => $this->image_url,
            'mobile_image'     => $this->mobile_image,
            'mobile_image_url' => $this->mobile_image_url,
            'link'             => $this->link,
            'button_text'      => $this->button_text,
            'position'         => $this->position,
            'sort_order'       => $this->sort_order,
            'is_active'        => $this->is_active,
            'starts_at'        => $this->starts_at,
            'ends_at'          => $this->ends_at,
            'created_at'       => $this->created_at,
            'updated_at'       => $this->updated_at,
        ];
    }
}
