<?php

namespace Modules\Support\Models;

use Illuminate\Database\Eloquent\Model;

class CannedResponse extends Model
{
    protected $fillable = [
        'title',
        'body',
        'category',
        'created_by',
    ];
}
