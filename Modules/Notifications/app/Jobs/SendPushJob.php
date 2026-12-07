<?php

namespace Modules\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Notifications\Contracts\PushSender;
use Modules\Notifications\Models\NotificationFailure;
use Throwable;

class SendPushJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var int[] */
    public array $backoff = [15, 60, 300];

    public function __construct(
        public int $userId,
        public string $title,
        public string $body,
        public array $data = [],
    ) {
    }

    public function handle(PushSender $sender): void
    {
        $sender->send((string) $this->userId, $this->title, $this->body, $this->data);
    }

    public function queue(): string
    {
        return 'notifications';
    }

    public function failed(Throwable $e): void
    {
        NotificationFailure::create([
            'user_id'   => $this->userId,
            'channel'   => 'push',
            'recipient' => (string) $this->userId,
            'message'   => $this->title,
            'error'     => mb_substr($e->getMessage(), 0, 2000),
            'attempts'  => $this->attempts(),
        ]);
    }
}
