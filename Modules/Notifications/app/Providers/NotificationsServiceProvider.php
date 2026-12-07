<?php

namespace Modules\Notifications\Providers;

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
        $this->app->bind(\Modules\Notifications\Contracts\SmsSender::class, fn () => config('services.sms.url')
            ? new \Modules\Notifications\Services\Channels\HttpSmsSender()
            : new \Modules\Notifications\Services\Channels\LogSmsSender());

        $this->app->bind(\Modules\Notifications\Contracts\PushSender::class, fn () => config('services.push.url')
            ? new \Modules\Notifications\Services\Channels\HttpPushSender()
            : new \Modules\Notifications\Services\Channels\LogPushSender());
    }
}
