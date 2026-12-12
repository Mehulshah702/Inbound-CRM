<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KbSource extends Model
{
    protected $guarded = [];

    protected $casts = ['meta' => 'array', 'is_active' => 'boolean', 'shareable' => 'boolean', 'always_use' => 'boolean', 'last_used_at' => 'datetime', 'synced_at' => 'datetime'];

    public function chunks()
    {
        return $this->hasMany(KbChunk::class, 'source_id');
    }

    /** Full path of a stored file. */
    public function filePath(): ?string
    {
        return $this->path ? \App\Support\Tenant::files($this->path) : null;
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->mime, 'image/');
    }
}
