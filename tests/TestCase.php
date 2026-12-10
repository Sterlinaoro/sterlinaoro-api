<?php

namespace Tests;

use Closure;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * In un test tutte le richieste girano nella stessa applicazione e i callback di fine richiesta
     * (`dispatchAfterResponse`, per esempio l'invio del codice) non si svuotano mai: la richiesta successiva
     * rieseguirebbe gli invii precedenti. In produzione ogni richiesta e' un processo nuovo.
     * Dopo ogni richiesta si tolgono quindi solo i callback aggiunti da quella richiesta.
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $callbacks = fn () => $this->terminatingCallbacks;
        $prima = count(Closure::bind($callbacks, $this->app, Application::class)());

        try {
            return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            Closure::bind(function () use ($prima) {
                $this->terminatingCallbacks = array_slice($this->terminatingCallbacks, 0, $prima);
            }, $this->app, Application::class)();
        }
    }
}
