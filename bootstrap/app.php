<?php

use App\Http\Middleware\AuthInstallation;
use App\Http\Middleware\RejectPortfolioFields;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'reject.portfolio' => RejectPortfolioFields::class,
            'auth.installation' => AuthInstallation::class,
        ]);
        $middleware->appendToGroup('api', RejectPortfolioFields::class);
        $middleware->append(SecurityHeaders::class);
        // Servizio solo API, senza pagina di login: gli ospiti ricevono sempre il 401 JSON, anche senza
        // `Accept: application/json` (il redirect predefinito a route('login') darebbe un errore 500).
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => ! $request->is('cancella-account*'));
    })->create();
