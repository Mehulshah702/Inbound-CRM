<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Contact extends Model
{
    protected $guarded = [];
    protected $casts = ['opted_out' => 'boolean', 'blocked_at' => 'datetime'];

    /** Set when this number belongs to one of the company's own staff (see App\Pilot\Staff\StaffDesk). */
    public function staffAgent()
    {
        return $this->belongsTo(Agent::class, 'staff_agent_id');
    }

    public function leads()
    {
        return $this->hasMany(Lead::class);
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
