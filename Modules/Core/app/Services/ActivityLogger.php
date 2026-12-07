<?php

namespace Modules\Core\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\ActivityLog;

/**
 * One place that writes an audit row.
 *
 * Callers pass the before/after values they care about; the actor, ip and agent
 * are filled here so no call site can forget who did it.
 */
class ActivityLogger
{
    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public function log(string $module, string $action, Model $subject, array $old = [], array $new = [], ?int $actorId = null): ActivityLog
    {
        return ActivityLog::create([
            'user_id'      => $actorId ?? Auth::id(),
            'module'       => $module,
            'action'       => $action,
            'subject_type' => $subject::class,
            'subject_id'   => $subject->getKey(),
            'old_values'   => $old ?: null,
            'new_values'   => $new ?: null,
            'ip'           => request()?->ip(),
            'user_agent'   => request()?->userAgent(),
        ]);
    }

    /**
     * Only the keys that actually changed, so the log reads as a diff.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{old: array<string, mixed>, new: array<string, mixed>}
     */
    public function diff(array $before, array $after): array
    {
        $old = [];
        $new = [];

        foreach ($after as $key => $value) {
            $previous = $before[$key] ?? null;

            if ($previous !== $value) {
                $old[$key] = $previous;
                $new[$key] = $value;
            }
        }

        return ['old' => $old, 'new' => $new];
    }
}
