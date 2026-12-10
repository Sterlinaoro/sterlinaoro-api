<?php

namespace App\Auth;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/** S1: scadenza dell'accesso per inattività. Un token vale se l'ultimo uso (o, se mai usato, la creazione) e' recente. */
class TokenIdle
{
    private static function limite(): Carbon
    {
        return now()->subDays((int) config('sterlinaoro.token_idle_days'));
    }

    public static function isActive(PersonalAccessToken $token): bool
    {
        return ($token->last_used_at ?? $token->created_at)?->gt(self::limite()) === true;
    }

    /** Token scaduti per inattività (la stessa regola di isActive, in SQL). */
    public static function scaduti(): Builder
    {
        $limite = self::limite();

        return PersonalAccessToken::query()->where(fn (Builder $q) => $q
            ->where('last_used_at', '<=', $limite)
            ->orWhere(fn (Builder $q) => $q->whereNull('last_used_at')->where('created_at', '<=', $limite)));
    }
}
