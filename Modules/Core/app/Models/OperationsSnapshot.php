<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One frozen payload per day, so month-over-month numbers do not drift when
 * orders are edited later.
 */
class OperationsSnapshot extends Model
{
    protected $table = 'operations_snapshots';

    protected $fillable = [
        'captured_on',
        'metrics',
    ];

    protected $casts = [
        'captured_on' => 'date',
        'metrics'     => 'array',
    ];
}
