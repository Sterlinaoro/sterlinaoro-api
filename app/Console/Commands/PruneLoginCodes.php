<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneLoginCodes extends Command
{
    protected $signature = 'login-codes:prune';

    protected $description = 'Cancella i codici di accesso scaduti';

    public function handle(): int
    {
        $count = DB::table('login_codes')->where('expires_at', '<', now())->delete();

        $this->info("Codici di accesso cancellati: {$count}");

        return self::SUCCESS;
    }
}
