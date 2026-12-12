<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A fingerprint / face sign-in registered on one device (a WebAuthn passkey). Only the public key is kept. */
class Passkey extends Model
{
    protected $guarded = [];
    protected $casts = ['last_used_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
