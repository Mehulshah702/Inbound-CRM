<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $guarded = [];
    protected $casts = ['paid_at'=>'datetime','shipped_at'=>'datetime','delivered_at'=>'datetime','review_asked_at'=>'datetime','reorder_asked_at'=>'datetime','total'=>'float','subtotal'=>'float','discount'=>'float'];

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function campaign()
    {
        return $this->belongsTo(Campaign::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }
}
