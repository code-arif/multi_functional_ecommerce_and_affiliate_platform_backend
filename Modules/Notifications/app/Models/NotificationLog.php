<?php

namespace Modules\Notifications\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Traits\HasUuid;
use Modules\Product\Models\Product;

class NotificationLog extends Model
{
    use HasUuid;

    protected $fillable = [
        'sender_id',
        'recipient_id',
        'recipient_group',
        'product_id',
        'context',
        'channel',
        'type',
        'title',
        'message',
        'action_url',
        'in_app_sent',
        'email_sent',
        'status',
        'error_message',
        'meta',
        'sent_at',
    ];

    protected $casts = [
        'in_app_sent' => 'boolean',
        'email_sent'  => 'boolean',
        'meta'        => 'array',
        'sent_at'     => 'datetime',
    ];

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
