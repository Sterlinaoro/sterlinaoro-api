<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Soglia di prezzo di un'installazione. Chiave primaria composta (installation_id, kind), che Eloquent non gestisce:
 * il modello serve per leggere; le scritture si fanno con query (insertOrIgnore, update, delete) filtrate per
 * installation_id e kind, mai con save()/update()/delete()/refresh() sull'istanza (senza chiave falliscono).
 */
class Threshold extends Model
{
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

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
