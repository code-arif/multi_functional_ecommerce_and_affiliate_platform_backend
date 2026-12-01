<?php

namespace Modules\Checkout\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\HasUuid;

class CheckoutIdempotencyKey extends Model
{
    use HasUuid;

    protected $table = 'checkout_idempotency_keys';

    protected $fillable = [
        'user_id',
        'idempotency_key',
        'request_hash',
        'cart_uuid',
        'group_id',
        'status',
        'response_status',
        'response_payload',
        'error_message',
        'expires_at',
    ];

    protected $casts = [
        'response_payload' => 'array',
        'response_status'  => 'integer',
        'expires_at'       => 'datetime',
    ];
}
