<?php

namespace Modules\Cms\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasUuid;

class Banner extends Model
{
    use HasUuid;
    use SoftDeletes;

    public const POSITIONS = [
        'hero_slider',
        'home_top_left',
        'home_top_mid_1',
        'home_top_mid_2',
        'home_top_right',
        'homepage_top',
        'homepage_middle',
        'home_mid_left',
        'home_mid_right',
        'homepage_bottom',
        'shop_top',
        'shop_sidebar',
        'sidebar',
        'promotional',
        'category_banner',
        'vendor_banner',
    ];

    protected $fillable = [
        'title',
        'subtitle',
        'description',
        'badge',
        'price_note',
        'image',
        'mobile_image',
        'link',
        'button_text',
        'position',
        'sort_order',
        'is_active',
        'starts_at',
        'ends_at',
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'sort_order' => 'integer',
        'starts_at'  => 'datetime',
        'ends_at'    => 'datetime',
    ];

    public function resolveRouteBinding($value, $field = null)
    {
        if ($field) {
            return parent::resolveRouteBinding($value, $field);
        }

        if (is_numeric($value)) {
            return $this->where('id', (int) $value)->firstOrFail();
        }

        return $this->where($this->getUuidColumn(), $value)->firstOrFail();
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>', now());
            });
    }

    public function scopeByPosition($query, string $position)
    {
        return $query->where('position', $position);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function getImageUrlAttribute(): ?string
    {
        if (!$this->image) {
            return null;
        }

        if (str_starts_with($this->image, 'http') || str_starts_with($this->image, '/')) {
            return $this->image;
        }

        return asset('storage/' . $this->image);
    }

    public function getMobileImageUrlAttribute(): ?string
    {
        if (!$this->mobile_image) {
            return null;
        }

        if (str_starts_with($this->mobile_image, 'http') || str_starts_with($this->mobile_image, '/')) {
            return $this->mobile_image;
        }

        return asset('storage/' . $this->mobile_image);
    }
}
