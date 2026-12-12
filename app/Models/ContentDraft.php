<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentDraft extends Model
{
    protected $guarded = [];

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }
}
