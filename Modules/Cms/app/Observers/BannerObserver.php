<?php

namespace Modules\Cms\Observers;

use Illuminate\Support\Facades\Cache;
use Modules\Cms\Models\Banner;

class BannerObserver
{
    public function created(Banner $banner): void
    {
        $this->clearCache($banner);
    }

    public function updated(Banner $banner): void
    {
        $this->clearCache($banner);
    }

    public function deleted(Banner $banner): void
    {
        $this->clearCache($banner);
    }

    private function clearCache(Banner $banner): void
    {
        try {
            Cache::tags(['banners', 'cms', 'homepage'])->flush();
        } catch (\Throwable) {
            // Cache store may not support tags
        }

        Cache::forget('cms.homepage');
        Cache::forget("cms.banners.{$banner->position}");
    }
}
