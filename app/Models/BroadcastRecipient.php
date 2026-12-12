<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BroadcastRecipient extends Model
{
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['sent_at'=>'datetime'];

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function broadcast()
    {
        return $this->belongsTo(Broadcast::class);
    }
}
