<?php

namespace App\Models;

use App\Models\Concerns\HasStableUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;


class Supplier extends Model
{
    use HasFactory, HasStableUuid;

    protected $fillable = [
        'uuid',
        'name',
        'contact_person',
        'phone',
        'email',
        'address',
        'gst_number',
        'opening_balance'
    ];
    public function purchases()
{
    return $this->hasMany(Purchase::class);
}
}
