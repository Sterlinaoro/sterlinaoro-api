<?php

namespace App\Http\Controllers;

use App\Auth\LoginCodeService;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    public function __construct(private LoginCodeService $codes) {}

    public function code(Request $request): JsonResponse
    {
        $email = $this->validatedEmail($request);

        $this->codes->issue($email);

        return response()->json(['stato' => 'inviato'], 202);
    }

    public function verify(Request $request): JsonResponse
    {
        $email = $this->validatedEmail($request);
        $request->validate(['codice' => ['required', 'string', 'max:20']]);

        // Controllo senza consumare: se manca il consenso ai termini il codice resta valido.
        if (! $this->codes->verify($email, (string) $request->input('codice'), consume: false)) {
            return response()->json(['error' => 'codice_non_valido'], 422);
        }

        $user = User::where('email', $email)->first();
        $nuovo = $user === null;

        if ($nuovo) {
            if ($request->boolean('accetto_termini') !== true) {
                return response()->json(['error' => 'termini_richiesti'], 422);
            }
            try {
                $user = User::create(['email' => $email, 'terms_accepted_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                // Verifica parallela per la stessa email: l'account l'ha creato l'altra richiesta.
                $user = User::where('email', $email)->firstOrFail();
                $nuovo = false;
            }
        }

        $this->codes->consume($email);
        $user->forceFill(['last_seen_at' => now()])->save();

        return response()->json([
            'token' => $user->createToken('app')->plainTextToken,
            'nuovo_account' => $nuovo,
        ]);
    }

    private function validatedEmail(Request $request): string
    {
        $request->merge(['email' => LoginCodeService::normalize($request->input('email'))]);
        // S-28 (testo approvato il 9/12): lo stesso messaggio per email mancante, non valida o troppo lunga.
        $invalid = 'Inserisci un indirizzo email valido.';
        $request->validate(['email' => ['required', 'email', 'max:254']], [
            'email.required' => $invalid,
            'email.email' => $invalid,
            'email.max' => $invalid,
        ]);

        return $request->input('email');
    }
}
