<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One piece of work kept in the data room: research, a list, a draft, meeting notes. */
class Document extends Model
{
    protected $guarded = [];
    protected $casts = ['sources' => 'array', 'web' => 'boolean'];

    public function agent()
    {
        return $this->belongsTo(Agent::class);
    }

    public function task()
    {
        return $this->belongsTo(Task::class);
    }
}
