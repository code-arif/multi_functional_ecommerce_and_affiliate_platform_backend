<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\Http;
use Modules\Notifications\Contracts\SmsSender;

/** Generic HTTP SMS gateway: POST {to, message} with a bearer token. */
class HttpSmsSender implements SmsSender
{
    public function send(string $to, string $message): void
    {
        Http::withToken((string) config('services.sms.token'))
            ->timeout(10)
            ->post((string) config('services.sms.url'), [
                'to'      => $to,
                'message' => $message,
                'sender'  => config('services.sms.sender'),
            ])
            ->throw();
    }
}
