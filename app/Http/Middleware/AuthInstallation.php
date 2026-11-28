<?php

namespace App\Http\Middleware;

use App\Models\Installation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autentica l'installazione anonima con `Authorization: Installation <id>:<segreto>`.
 * Non tocca la guardia degli account e non autentica alcun utente Sanctum.
 * last_seen_at si aggiorna al massimo una volta al minuto.
 */
class AuthInstallation
{
    public function handle(Request $request, Closure $next): Response
    {
        $installation = $this->resolve((string) $request->header('Authorization', ''));

        if ($installation === null) {
            return response()->json(['error' => 'installazione_non_valida'], 401);
        }

        if ($installation->last_seen_at === null || $installation->last_seen_at->lt(now()->subMinute())) {
            $installation->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        $request->attributes->set('installation', $installation);

        return $next($request);
    }

    private function resolve(string $header): ?Installation
    {
        if (! preg_match('/^Installation ([0-9A-Za-z]{26}):([0-9a-f]{64})$/', $header, $m)) {
            return null;
        }

        return Installation::findByCredential($m[1], $m[2]);
    }
}
