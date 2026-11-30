<?php

namespace Modules\Cms\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\Cms\Models\Banner;
use Modules\Cms\Models\CmsPage;
use Modules\Cms\Observers\BannerObserver;
use Modules\Cms\Policies\BannerPolicy;
use Modules\Cms\Policies\CmsPolicy;

class EventServiceProvider extends ServiceProvider
{
    protected $policies = [
        CmsPage::class => CmsPolicy::class,
        Banner::class  => BannerPolicy::class,
    ];

    protected $observers = [
        Banner::class => [BannerObserver::class],
    ];

    public function boot(): void
    {
        parent::boot();
    }
}
