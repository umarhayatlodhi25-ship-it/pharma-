<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FirebaseSyncLog extends Model
{
    public $timestamps = false;

    protected $table = 'firebase_sync_logs';

    protected $fillable = [
        'outbox_id',
        'event_id',
        'pharmacy_id',
        'status',
        'http_status',
        'message',
        'duration_ms',
        'created_at',
    ];

    protected $casts = [
        'http_status' => 'integer',
        'duration_ms' => 'integer',
        'created_at' => 'datetime',
    ];

    public function outbox(): BelongsTo
    {
        return $this->belongsTo(FirebaseSyncOutbox::class, 'outbox_id');
    }
}

