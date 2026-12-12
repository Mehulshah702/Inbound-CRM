<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Prospect extends Model
{
    protected $guarded = [];
    protected $casts = ['extra' => 'array', 'sent_at' => 'datetime'];

    public function list()
    {
        return $this->belongsTo(ProspectList::class, 'prospect_list_id');
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function label(): string
    {
        return $this->name ?: ($this->company ?: ($this->phone ? '+'.$this->phone : 'Unnamed'));
    }
}
