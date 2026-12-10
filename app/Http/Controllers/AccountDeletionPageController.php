<?php

namespace App\Http\Controllers;

use App\Accounts\DeleteAccount;
use App\Auth\LoginCodeService;
use App\Jobs\SendAccountDeletionCode;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Pagina web (richiesta da Google Play) per cancellare l'account senza l'app, con codice via email. */
class AccountDeletionPageController extends Controller
{
    private const SESSION_RICHIESTA = 'cancellazione.richiesta';

    public function __construct(private LoginCodeService $codes, private DeleteAccount $deleteAccount) {}

    public function show(): View
    {
        return view('cancella-account', ['step' => 'email']);
    }

    public function sendCode(Request $request): View
    {
        $email = LoginCodeService::normalize($request->input('email'));

        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc,filter', 'max:254']])->fails()) {
            return view('cancella-account', ['step' => 'email', 'error' => 'Inserisci un indirizzo email valido.']);
        }

        // Tetto di errori raggiunto per l'email: stessa pagina 429 del middleware throttle.
        if ($this->codes->isLocked($email, LoginCodeService::SCOPO_CANCELLAZIONE)) {
            throw new ThrottleRequestsException('Too Many Attempts.');
        }

        // La richiesta resta nella sessione e non va mai nella pagina: un codice di cancellazione non puo servire
        // per accedere dall'API.
        $richiesta = LoginCodeService::nuovaRichiesta();
        $request->session()->put(self::SESSION_RICHIESTA, $richiesta);
        // Nuovo id di sessione: una sessione fissata dall'esterno non puo sovrascrivere la richiesta di un altro.
        $request->session()->migrate(true);

        // Risposta identica sia che l'account esista sia che non esista, e stesso lavoro nella richiesta: un solo
        // inserimento in coda. Ricerca, codice e invio mail li fa il job (scheduler), niente canale temporale.
        SendAccountDeletionCode::dispatch($email, $richiesta);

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

        // Email non valida (anche non ASCII): nessun lavoro sul database, stesso messaggio degli altri errori.
        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc,filter', 'max:254']])->fails()) {
            return view('cancella-account', ['step' => 'code', 'email' => $email, 'error' => 'Codice non valido o scaduto.']);
        }

        // Stesso lavoro sul database che l'account esista o no: verifica del codice e ricerca, poi la decisione.
        // Verifica senza consumo: se l'account si cancella, DeleteAccount elimina anche i codici dell'email.
        // La richiesta si legge solo dalla sessione, mai dal form.
        $richiesta = $request->session()->get(self::SESSION_RICHIESTA);
        $valid = is_string($richiesta) && $this->codes->verify($email, $richiesta, LoginCodeService::SCOPO_CANCELLAZIONE, $code, consume: false);
        $user = User::where('email', $email)->first();

        if (! $user || ! $valid) {
            return view('cancella-account', [
                'step' => 'code',
                'email' => $email,
                'error' => 'Codice non valido o scaduto.',
            ]);
        }

        $this->deleteAccount->handle($user);
        $request->session()->forget(self::SESSION_RICHIESTA);

        return view('cancella-account', [
            'step' => 'done',
            'message' => 'Account cancellato. I dati del tuo account sono stati eliminati.',
        ]);
    }
}
