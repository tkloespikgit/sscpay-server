<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformMonitorAlert extends Model
{
    protected $guarded = ['id'];

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'history' => 'array',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'assignee_id' => 'integer',
            'version' => 'integer',
            'ai_diagnosis' => 'array',
        ];
    }
}
