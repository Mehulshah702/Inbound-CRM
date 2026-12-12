<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StageRule extends Model
{
    protected $guarded = [];
    protected $casts = ['is_active' => 'boolean'];

    public const TRIGGERS = ['enter' => 'When a lead enters', 'stay' => 'When a lead stays (days)', 'quiet' => 'When there is no reply for (days)'];

    public const ACTIONS = [
        'message' => 'Send a WhatsApp message', 'ai_message' => 'AI writes and sends a message', 'file' => 'Send a file (price list, brochure)',
        'move' => 'Move to another stage', 'temperature' => 'Set priority', 'tag' => 'Add a tag', 'assign' => 'Give to a person',
        'handoff' => 'Hand the chat to a person', 'followup' => 'Set a follow-up', 'notify' => 'Tell me on WhatsApp',
    ];

    /** Actions that message the customer only run for leads that arrive in the stage after the rule was made. */
    public const MESSAGING = ['message', 'ai_message', 'file'];
}
