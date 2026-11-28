<?php

namespace App\Accounts;

use App\Auth\LoginCodeService;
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
            // Codici di accesso ancora presenti per l'email dell'account (legati all'email, non all'id).
            DB::table('login_codes')->where('email', LoginCodeService::normalize($user->email))->delete();
            $user->delete();
        });
    }
}
