<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class FirebaseSyncOutbox extends Model
{
    protected $table = 'firebase_sync_outbox';

    protected $fillable = [
        'event_id',
        'pharmacy_id',
        'branch_id',
        'event_type',
        'aggregate_type',
        'aggregate_uuid',
        'document_path',
        'payload',
        'version',
        'status',
        'attempts',
        'max_attempts',
        'next_retry_at',
        'locked_at',
        'locked_by',
        'synced_at',
        'last_error',
    ];

    protected $casts = [
        'payload' => 'array',
        'version' => 'integer',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'next_retry_at' => 'datetime',
        'locked_at' => 'datetime',
        'synced_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $item) {
            if (empty($item->event_id)) {
                $item->event_id = (string) Str::uuid();
            }
        });
    }

    public function logs(): HasMany
    {
        return $this->hasMany(FirebaseSyncLog::class, 'outbox_id');
    }
}

