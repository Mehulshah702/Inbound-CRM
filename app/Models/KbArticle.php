<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KbArticle extends Model
{
    protected $guarded = [];

    protected $casts = ['is_active' => 'boolean', 'always_use' => 'boolean', 'last_used_at' => 'datetime'];

    public function chunks()
    {
        return $this->hasMany(KbChunk::class, 'article_id');
    }
}
