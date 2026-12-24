<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavedComparison extends Model
{
    protected $fillable = [
        'user_id',
        'title',
        'payload_hash',
        'items_count',
        'payload',
    ];

    protected $hidden = [
        'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
