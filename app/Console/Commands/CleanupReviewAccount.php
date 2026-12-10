<?php

namespace App\Console\Commands;

use App\Accounts\DeleteAccount;
use App\Auth\LoginCodeService;
use App\Models\User;
use Illuminate\Console\Command;

class CleanupReviewAccount extends Command
{
    protected $signature = 'review:cleanup';

    protected $description = 'Cancella l\'account dei revisori degli store (STO_REVIEW_EMAIL), token compresi';

    public function handle(DeleteAccount $deleteAccount): int
    {
        $email = LoginCodeService::normalize(config('sterlinaoro.review_email'));
        $user = $email === '' ? null : User::where('email', $email)->first();

        // Stesso percorso della cancellazione dell'account (token e codici compresi).
        if ($user) {
            $deleteAccount->handle($user);
        }

        $this->info('Account dei revisori cancellati: '.($user ? 1 : 0));

        return self::SUCCESS;
    }
}
