<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /** Pagina di cancellazione: solo risorse dello stesso sito (CSS in `public/pagina.css`), nessuno script o stile in linea. */
    private const DELETION_PAGE_CSP = "default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'";

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        // Le risposte dell'API (errori compresi) contengono dati dell'utente: mai in cache di browser o proxy.
        if ($request->is('v1/*')) {
            $response->headers->set('Cache-Control', 'no-store');
        }

        if ($request->is('cancella-account*')) {
            $response->headers->set('Content-Security-Policy', self::DELETION_PAGE_CSP);
        }

        return $response;
    }
}
