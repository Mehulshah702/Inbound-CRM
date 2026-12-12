<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Approval extends Model
{
    protected $guarded = [];
    protected $casts = ['payload'=>'array','decided_at'=>'datetime'];

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }
}
