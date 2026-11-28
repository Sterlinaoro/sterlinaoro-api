<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Privacy: il server non deve mai ricevere dati di portafoglio.
 * Rifiuta (422) qualunque corpo/query che contenga, a qualsiasi profondita,
 * una chiave vietata. Unica eccezione: la richiesta di preventivo.
 */
class RejectPortfolioFields
{
    /**
     * Confronto esatto, senza distinzione tra maiuscole e minuscole: `min_eur_g`/`max_eur_g` (le soglie
     * arrotondate) restano ammesse.
     */
    public const FORBIDDEN_KEYS = [
        'voci', 'items', 'portafoglio', 'quantita', 'fino_g', 'grammi', 'valore', 'peso', 'titolo',
        // campi del portafoglio cifrato sul telefono (spec §5.3)
        'fino_g_unita', 'peso_lordo_g', 'titolo_millesimi', 'soglie_utente', 'min_eur', 'max_eur', 'min_pct', 'max_pct',
    ];

    public const EXEMPT_ROUTE = 'quote-requests.store';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->route()?->getName() === self::EXEMPT_ROUTE) {
            return $next($request);
        }

        if ($this->containsForbiddenKey($request->all())) {
            return response()->json(['error' => 'campo_non_ammesso'], 422);
        }

        return $next($request);
    }

    private function containsForbiddenKey(mixed $data): bool
    {
        if (! is_array($data)) {
            return false;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                return true;
            }
            if ($this->containsForbiddenKey($value)) {
                return true;
            }
        }

        return false;
    }
}
