<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Threshold extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price_eur_g' => 'decimal:2',
            'active' => 'boolean',
            'triggered_at' => 'datetime',
        ];
    }
}
