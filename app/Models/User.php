<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'is_director',
        'prefs',
        'last_seen_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'pin_hash',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_director' => 'boolean',
        'prefs' => 'array',
        'last_seen_at' => 'datetime',
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'pin_locked_until' => 'datetime',
    ];

    public const PREFS = [
        'theme' => 'system', 'accent' => 'blue', 'scale' => 100, 'density' => 'comfortable', 'side' => 'full', 'menu' => 'rail', 'rail' => null, 'tab_bar' => false,   // the open-screens tab bar: off unless switched on in Settings → Appearance
        'office_bubbles' => true, 'office_names' => true, 'office_motion' => true,
        'ui' => 'auto', 'style' => 'auto', 'motion' => 'full',   // Studio or Classic interface (auto = the company's default), Studio style, animations
    ];

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function agent()
    {
        return $this->hasOne(Agent::class);
    }

    /** Appearance and workspace choices, with defaults filled in. */
    public function prefs(): array
    {
        $saved = is_array($this->prefs) ? $this->prefs : (json_decode((string) $this->prefs, true) ?: []);

        return array_merge(self::PREFS, array_intersect_key($saved, self::PREFS));
    }

    /** May this person open the given area of Pilot? The Director may open everything. */
    public function allows(string $area): bool
    {
        if ($this->is_director) {
            return true;
        }

        return in_array($area, $this->role?->permissions ?? [], true);
    }

    /** A detailed ability from the role (see Role::ABILITIES). Older roles without abilities may do everything their areas allow. */
    public function can_do(string $ability): bool
    {
        if ($this->is_director) {
            return true;
        }
        $abilities = $this->role?->abilities;

        return $abilities === null || in_array($ability, $abilities, true);
    }
}
