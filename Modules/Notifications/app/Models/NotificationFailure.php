<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/** A notification that exhausted its retries — the dead-letter queue. */
class NotificationFailure extends Model
{
    protected $fillable = [
        'user_id',
        'channel',
        'recipient',
        'message',
        'error',
        'attempts',
    ];
}
