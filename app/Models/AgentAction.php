<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One thing an employee actually did: created a lead, sent a message, saved a document… */
class AgentAction extends Model
{
    protected $guarded = [];
    protected $casts = ['input' => 'array'];

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }
}
