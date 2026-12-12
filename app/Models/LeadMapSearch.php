<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeadMapSearch extends Model
{
    protected $guarded = [];

    protected $casts = ['place' => 'array', 'query' => 'array', 'sources' => 'array', 'steps' => 'array', 'items' => 'array'];

    /** A search that stopped updating (Pilot restarted mid-way) is shown as stopped, not running forever. */
    public function stale(): bool
    {
        return $this->status === 'running' && $this->updated_at && $this->updated_at->lt(now()->subMinutes(6));
    }

    public function out(): array
    {
        $status = $this->stale() ? 'failed' : $this->status;

        return ['id' => $this->id, 'text' => $this->text, 'q' => ['what' => $this->what, 'where' => $this->where_name] + (array) $this->query, 'place' => $this->place,
            'status' => $status, 'steps' => (object) ($this->steps ?? []), 'items' => array_values((array) ($this->items ?? [])), 'error' => $this->stale() ? 'Stopped: Pilot restarted during the search.' : $this->error,
            'list_id' => $this->list_id, 'when' => $this->created_at?->diffForHumans()];
    }
}
