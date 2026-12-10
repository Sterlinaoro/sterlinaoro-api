<?php

use App\Http\Middleware\AuthInstallation;
use App\Http\Middleware\RejectPortfolioFields;
use App\Http\Middleware\RequireHttps;
use App\Http\Middleware\RequireMinAppVersion;
use App\Http\Middleware\SecurityHeaders;
use App\Support\LogSicurezza;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'reject.portfolio' => RejectPortfolioFields::class,
            'auth.installation' => AuthInstallation::class,
        ]);
        $middleware->appendToGroup('api', RejectPortfolioFields::class);
        // Versione minima dell'app: per prima nel gruppo api, prima dell'autenticazione.
        $middleware->prependToGroup('api', RequireMinAppVersion::class);
        // SecurityHeaders per primo: avvolge anche le risposte di RequireHttps.
        $middleware->append(SecurityHeaders::class);
        $middleware->append(RequireHttps::class);
        // Servizio solo API, senza pagina di login: gli ospiti ricevono sempre il 401 JSON, anche senza
        // `Accept: application/json` (il redirect predefinito a route('login') darebbe un errore 500).
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // S4: le 429 (limitatori e tetti di errori) lasciano un warning: al massimo una riga al minuto per (messaggio, rotta, rete)
        // e 300 righe l'ora in tutto; la risposta resta quella di sempre.
        $exceptions->render(function (ThrottleRequestsException $e, Request $request): ?Response {
            LogSicurezza::avviso('Limite di richieste superato', $request);

            return null;
        });
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => ! $request->is('cancella-account*'));
    })->create();
