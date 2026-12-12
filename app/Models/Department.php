<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An office (room) on the floor: the Director's office, a manager's cabin, or a team room. */
class Department extends Model
{
    protected $guarded = [];

    public function agents()
    {
        return $this->hasMany(Agent::class);
    }
}
