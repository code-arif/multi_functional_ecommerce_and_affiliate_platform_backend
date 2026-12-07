<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\Http;
use Modules\Notifications\Contracts\PushSender;

/** Generic HTTP push gateway: POST {user, title, body, data}. */
class HttpPushSender implements PushSender
{
    public function send(string $userId, string $title, string $body, array $data = []): void
    {
        Http::withToken((string) config('services.push.token'))
            ->timeout(10)
            ->post((string) config('services.push.url'), compact('userId', 'title', 'body', 'data'))
            ->throw();
    }
}
