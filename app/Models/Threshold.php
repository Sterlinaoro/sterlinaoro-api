<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function installation(): BelongsTo
    {
        return $this->belongsTo(Installation::class);
    }
}
