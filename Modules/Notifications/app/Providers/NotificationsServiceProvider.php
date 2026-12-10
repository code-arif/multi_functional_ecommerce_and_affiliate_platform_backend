<?php

namespace Modules\Notifications\Providers;

use Modules\Notifications\Contracts\PushSender;
use Modules\Notifications\Contracts\SmsSender;
use Modules\Notifications\Services\Channels\HttpPushSender;
use Modules\Notifications\Services\Channels\HttpSmsSender;
use Modules\Notifications\Services\Channels\LogPushSender;
use Modules\Notifications\Services\Channels\LogSmsSender;
use Nwidart\Modules\Support\ModuleServiceProvider;

class NotificationsServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Notifications';

    protected string $nameLower = 'notifications';

    protected array $providers = [
        RouteServiceProvider::class,
    ];

    public function register(): void
    {
        parent::register();

        // P5: a real gateway when one is configured, otherwise log the message.
        $this->app->bind(SmsSender::class, fn () => config('services.sms.url')
            ? new HttpSmsSender
            : new LogSmsSender);

        $this->app->bind(PushSender::class, fn () => config('services.push.url')
            ? new HttpPushSender
            : new LogPushSender);
    }
}
