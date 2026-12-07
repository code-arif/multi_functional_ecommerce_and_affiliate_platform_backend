<?php

namespace Modules\Notifications\Services\Channels;

use Illuminate\Support\Facades\Log;
use Modules\Notifications\Contracts\PushSender;

class LogPushSender implements PushSender
{
    public function send(string $userId, string $title, string $body, array $data = []): void
    {
        Log::channel('notifications')->info('PUSH', compact('userId', 'title', 'body', 'data'));
    }
}
