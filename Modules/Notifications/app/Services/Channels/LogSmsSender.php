<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\Log;
use Modules\Notifications\Contracts\SmsSender;

/** Default driver for local/staging: records the message instead of sending. */
class LogSmsSender implements SmsSender
{
    public function send(string $to, string $message): void
    {
        Log::channel('notifications')->info('SMS', ['to' => $to, 'message' => $message]);
    }
}
