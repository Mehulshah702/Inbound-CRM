<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    protected $guarded = [];
    protected $casts = ['permissions' => 'array', 'abilities' => 'array', 'is_system' => 'boolean'];

    /** Things a role may do inside the areas it can open. */
    public const ABILITIES = [
        'approve' => 'Approve messages and actions waiting for an OK',
        'assign_tasks' => 'Give tasks to employees and call meetings',
        'all_chats' => 'See every WhatsApp chat and lead (not only their own)',
        'delete_chats' => 'Delete, clear and block chats',
        'broadcast' => 'Send broadcasts to many customers',
        'edit_knowledge' => 'Change Knowledge (answers, files, websites)',
        'export' => 'Download data (CSV files, chat exports)',
        'datacenter' => 'Enter the data center (the passcode is still needed)',
        'see_numbers' => 'See sales numbers and reports',
    ];

    public function users()
    {
        return $this->hasMany(User::class);
    }
}
