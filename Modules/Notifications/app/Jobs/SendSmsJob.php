<?php

namespace Modules\Notifications\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Notifications\Contracts\SmsSender;
use Modules\Notifications\Models\NotificationFailure;
use Throwable;

/**
 * One queued SMS with retries; exhausted attempts land in the dead-letter
 * table so support can see who never got the message.
 */
class SendSmsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /** @var int[] */
    public array $backoff = [15, 60, 300];

    public function __construct(
        public string $to,
        public string $message,
        public ?int $userId = null,
    ) {
    }

    public function handle(SmsSender $sender): void
    {
        $sender->send($this->to, $this->message);
    }

    public function queue(): string
    {
        return 'notifications';
    }

    public function failed(Throwable $e): void
    {
        NotificationFailure::create([
            'user_id'   => $this->userId,
            'channel'   => 'sms',
            'recipient' => $this->to,
            'message'   => $this->message,
            'error'     => mb_substr($e->getMessage(), 0, 2000),
            'attempts'  => $this->attempts(),
        ]);
    }
}
