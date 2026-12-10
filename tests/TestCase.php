<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Nessuna prova chiama davvero WordPress, Zoho o Expo (un .env locale potrebbe avere URL e chiavi vere):
        // chi usa Http::fake() lo sovrascrive.
        Http::preventStrayRequests();
    }
}
