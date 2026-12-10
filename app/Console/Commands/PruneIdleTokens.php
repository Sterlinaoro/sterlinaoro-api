<?php

namespace App\Console\Commands;

use App\Auth\TokenIdle;
use Illuminate\Console\Command;

class PruneIdleTokens extends Command
{
    protected $signature = 'tokens:prune';

    protected $description = 'Cancella i token di accesso non usati da più di STO_TOKEN_IDLE_DAYS giorni (180)';

    public function handle(): int
    {
        // Il controllo vero avviene a ogni richiesta (TokenIdle::isActive): qui si toglie solo ciò che non servirebbe più.
        $count = TokenIdle::scaduti()->delete();

        $this->info("Token scaduti per inattività cancellati: {$count}");

        return self::SUCCESS;
    }
}
