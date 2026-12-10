<?php

namespace Modules\Core\Observers;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Models\Setting;

class SettingObserver
{
    public function saved(Setting $setting): void
    {
        Cache::tags(['settings'])->flush();
    }

    public function deleted(Setting $setting): void
    {
        Cache::tags(['settings'])->flush();
    }
}
