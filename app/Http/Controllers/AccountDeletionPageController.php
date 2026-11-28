<?php

namespace App\Http\Controllers;

use App\Accounts\DeleteAccount;
use App\Auth\LoginCodeService;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Pagina web (richiesta da Google Play) per cancellare l'account senza l'app, con codice via email. */
class AccountDeletionPageController extends Controller
{
    public function __construct(private LoginCodeService $codes, private DeleteAccount $deleteAccount) {}

    public function show(): View
    {
        return view('cancella-account', ['step' => 'email']);
    }

    public function sendCode(Request $request): View
    {
        $email = LoginCodeService::normalize($request->input('email'));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email', 'max:254']])->fails()) {
            return view('cancella-account', ['step' => 'email', 'error' => 'Inserisci un indirizzo email valido.']);
        }

        // Risposta identica sia che l'account esista sia che non esista, e stesso lavoro prima della risposta:
        // ricerca, codice e invio mail avvengono dopo la risposta (niente canale temporale, nessuna enumerazione).
        defer(function () use ($email) {
            if (User::where('email', $email)->exists()) {
                $this->codes->issue($email);
            }
        });

        return view('cancella-account', [
            'step' => 'code',
            'email' => $email,
            'message' => "Se l'indirizzo è registrato, ti abbiamo inviato un codice. Inseriscilo qui sotto.",
        ]);
    }

    public function confirm(Request $request): View
    {
        $email = LoginCodeService::normalize($request->input('email'));
        $code = $request->input('codice');
        $code = is_string($code) ? trim($code) : '';

        // Stesso lavoro sul database che l'account esista o no: verifica del codice e ricerca, poi la decisione.
        // Verifica senza consumo: se l'account si cancella, DeleteAccount elimina anche i codici dell'email.
        $valid = $this->codes->verify($email, $code, consume: false);
        $user = User::where('email', $email)->first();

        if (! $user || ! $valid) {
            return view('cancella-account', [
                'step' => 'code',
                'email' => $email,
                'error' => 'Codice non valido o scaduto.',
            ]);
        }

        $this->deleteAccount->handle($user);

        return view('cancella-account', [
            'step' => 'done',
            'message' => 'Account cancellato. I dati del tuo account sono stati eliminati.',
        ]);
    }
}
