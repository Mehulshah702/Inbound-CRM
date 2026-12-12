<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Channel extends Model
{
    protected $guarded = [];
    protected $casts = ['is_active'=>'boolean','ai_enabled'=>'boolean','connected_at'=>'datetime'];

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }
}
