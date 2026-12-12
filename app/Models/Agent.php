<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Agent extends Model
{
    protected $guarded = [];
    protected $casts = ['enabled'=>'boolean','last_active_at'=>'datetime','avatar'=>'array'];

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function isHuman(): bool
    {
        return $this->type === 'human';
    }

    /** An AI employee with an automatic job (answering leads, follow-ups, orders…). */
    public function isCore(): bool
    {
        return $this->type === 'ai' && isset(\App\Pilot\Team::JOBS[$this->key]);
    }

    public function reportsTo()
    {
        return $this->belongsTo(Agent::class, 'reports_to_id');
    }

    public function job(): ?string
    {
        return $this->isCore() ? $this->key : null;
    }

    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    public function activities()
    {
        return $this->hasMany(Activity::class);
    }
}
