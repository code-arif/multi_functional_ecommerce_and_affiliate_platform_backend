<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;

class Sequence extends Model
{
    protected $table = 'sequences';

    protected $fillable = [
        'name',
        'current_value',
    ];

    protected $casts = [
        'current_value' => 'integer',
    ];
}
