<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Price extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'eur_oz' => 'decimal:4',
            'eur_g' => 'decimal:4',
        ];
    }
}
