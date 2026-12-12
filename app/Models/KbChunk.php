<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KbChunk extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['active' => 'boolean'];

    public function source()
    {
        return $this->belongsTo(KbSource::class, 'source_id');
    }

    public function article()
    {
        return $this->belongsTo(KbArticle::class, 'article_id');
    }
}
