<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['price'=>'float'];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
