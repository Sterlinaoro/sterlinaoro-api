<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Installation extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $hidden = ['secret_hash', 'push_token'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }

    public function thresholds(): HasMany
    {
        return $this->hasMany(Threshold::class);
    }

    public static function findByCredential(string $id, string $secret): ?self
    {
        $installation = static::find($id);

        if ($installation === null || ! hash_equals($installation->secret_hash, hash('sha256', $secret))) {
            return null;
        }

        return $installation;
    }
}
