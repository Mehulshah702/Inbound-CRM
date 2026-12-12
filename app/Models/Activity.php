<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Activity extends Model
{
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['created_at'=>'datetime'];

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }
}
