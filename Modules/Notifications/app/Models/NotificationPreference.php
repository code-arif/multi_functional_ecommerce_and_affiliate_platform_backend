<?php

namespace Modules\Notifications\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Per-user, per-category opt-in for the SMS and push channels.
 *
 * A user with no row gets both channels: opting out is explicit.
 */
class NotificationPreference extends Model
{
    protected $fillable = ['user_id', 'category', 'sms', 'push'];

    protected $casts = ['sms' => 'boolean', 'push' => 'boolean'];

    public static function allows(int $userId, string $category, string $channel): bool
    {
        $preference = static::query()
            ->where('user_id', $userId)
            ->where('category', $category)
            ->first();

        if ($preference === null) {
            return true;
        }

        return (bool) $preference->{$channel};
    }
}
