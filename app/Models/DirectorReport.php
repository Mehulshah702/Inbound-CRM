<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A report an employee sends after finishing (or failing) a piece of work. */
class DirectorReport extends Model
{
    protected $guarded = [];

    protected $casts = ['read_at' => 'datetime'];

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }
}
