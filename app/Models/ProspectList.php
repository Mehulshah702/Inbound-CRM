<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProspectList extends Model
{
    protected $guarded = [];
    protected $casts = ['skip_existing' => 'boolean'];

    public function prospects()
    {
        return $this->hasMany(Prospect::class);
    }

    public function channel()
    {
        return $this->belongsTo(Channel::class);
    }

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }
}
