<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Aggiornamento obbligatorio dell'app (R38). Con STO_MIN_APP_VERSION impostato, una richiesta con X-App-Version
 * (x.y.z) piu' vecchia del minimo riceve 426. Intestazione assente o non valida: la richiesta passa.
 */
class RequireMinAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $minima = (string) config('sterlinaoro.min_app_version');
        $versione = $request->header('X-App-Version');

        if ($minima !== '' && is_string($versione) && preg_match('/^\d+\.\d+\.\d+$/', $versione) === 1
            && version_compare($versione, $minima, '<')) {
            return response()->json(['error' => 'aggiorna_app'], 426);
        }

        return $next($request);
    }
}
