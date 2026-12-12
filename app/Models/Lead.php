<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Lead extends Model
{
    protected $guarded = [];
    protected $casts = ['labels'=>'array','custom'=>'array','memory'=>'array','profile'=>'array','value'=>'float','next_followup_at'=>'datetime','last_inbound_at'=>'datetime','last_outbound_at'=>'datetime','won_at'=>'datetime','stage_at'=>'datetime'];

    /** Where a lead came from. Set automatically for WhatsApp, ads, Lead finder and the AI team; chosen by hand otherwise. */
    public const SOURCES = [
        'whatsapp' => 'WhatsApp message', 'ad' => 'Ad (Meta / Google)', 'leadfinder' => 'Lead finder list', 'outgoing' => 'We messaged first',
        'manual' => 'Added by hand', 'call' => 'Phone call', 'walkin' => 'Walk-in / shop', 'referral' => 'Referral', 'indiamart' => 'IndiaMART',
        'website' => 'Website', 'exhibition' => 'Exhibition / meeting', 'dealer' => 'Through a dealer', 'import' => 'Imported list', 'accounts' => 'From Accounts', 'ai_team' => 'AI team', 'other' => 'Other',
    ];

    protected static function booted(): void
    {
        static::saving(function (Lead $lead) {
            if (! $lead->exists || $lead->isDirty('stage')) {
                $lead->stage_at = now();
            }
        });
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class);
    }

    public function campaign()
    {
        return $this->belongsTo(Campaign::class);
    }

    public function conversation()
    {
        return $this->hasOne(Conversation::class);
    }

    public function assignee()
    {
        return $this->belongsTo(Agent::class, 'assigned_agent_id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
