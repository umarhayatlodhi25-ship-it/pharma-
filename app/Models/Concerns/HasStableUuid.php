<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

trait HasStableUuid
{
    public static function bootHasStableUuid(): void
    {
        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }
}

