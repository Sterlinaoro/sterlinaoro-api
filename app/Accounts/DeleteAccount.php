<?php

namespace App\Accounts;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Cancella l'account: usata sia dall'API sia dalla pagina web di cancellazione. */
class DeleteAccount
{
    public function handle(User $user): void
    {
        DB::transaction(function () use ($user) {
            // personal_access_tokens non ha chiave esterna verso users; quote_requests va a cascata.
            $user->tokens()->delete();
            $user->delete();
        });
    }
}
