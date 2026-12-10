<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Con STO_REQUIRE_HTTPS attivo (default in produzione) il servizio non risponde in chiaro. L'API non reindirizza
 * mai (un client che segue il reindirizzamento rimanderebbe in chiaro token e codici): risponde 403. La pagina di
 * cancellazione, aperta da un browser, passa a https con un 301. Usa solo `$request->secure()`, che rispetta i proxy fidati.
 */
class RequireHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('sterlinaoro.require_https') || $request->secure()) {
            return $next($request);
        }

        if ($request->is('v1/*')) {
            return response()->json(['error' => 'https_richiesto'], 403);
        }

        if ($request->is('cancella-account*')) {
            return redirect()->away('https://'.$request->getHttpHost().$request->getRequestUri(), 301);
        }

        return response('', 403);
    }
}
