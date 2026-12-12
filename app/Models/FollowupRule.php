<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FollowupRule extends Model
{
    protected $guarded = [];
    protected $casts = ['is_active'=>'boolean'];
}
