<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Conversation extends Model
{
    protected $guarded = [];
    protected $casts = ['last_message_at' => 'datetime', 'reply_due_at' => 'datetime', 'pinned_at' => 'datetime', 'archived_at' => 'datetime', 'marked_unread' => 'boolean'];

    public function channel()
    {
        return $this->belongsTo(Channel::class);
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function messages()
    {
        return $this->hasMany(Message::class);
    }
}
