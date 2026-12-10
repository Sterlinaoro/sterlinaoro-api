<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Installazione anonima dell'app. Nessun orario memorizzato: l'id è casuale (32 cifre esadecimali) e l'ultimo
 * contatto è solo una data (`last_seen_on`, stringa Y-m-d in UTC), così non si può collegare a un account
 * confrontando i tempi.
 */
class Installation extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = ['secret_hash', 'push_token'];

    protected static function booted(): void
    {
        static::creating(function (Installation $installation) {
            if (empty($installation->id)) {
                $installation->id = bin2hex(random_bytes(16));
            }
            if (empty($installation->last_seen_on)) {
                $installation->last_seen_on = self::today();
            }
        });
    }

    /** Data di oggi (UTC) nel formato della colonna last_seen_on. */
    public static function today(): string
    {
        return now('UTC')->toDateString();
    }

    public function thresholds(): HasMany
    {
        return $this->hasMany(Threshold::class);
    }

    public static function findByCredential(string $id, #[\SensitiveParameter] string $secret): ?self
    {
        $installation = static::find($id);

        if ($installation === null || ! hash_equals($installation->secret_hash, hash('sha256', $secret))) {
            return null;
        }

        return $installation;
    }
}
