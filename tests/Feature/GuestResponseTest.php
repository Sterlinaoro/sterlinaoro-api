<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Richieste senza credenziali e senza `Accept: application/json`: sempre 401 JSON, mai 500 o redirect. */
class GuestResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_token_without_accept_header_returns_json_401(): void
    {
        $this->get('/v1/prices/latest')->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
        $this->get('/v1/account')->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
        $this->delete('/v1/account')->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_invalid_bearer_without_accept_header_returns_json_401(): void
    {
        $h = ['Authorization' => 'Bearer 1|non-valido'];

        $this->get('/v1/prices/latest', $h)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
        $this->get('/v1/account', $h)->assertStatus(401)->assertExactJson(['message' => 'Unauthenticated.']);
    }

    public function test_installation_routes_keep_their_401_body(): void
    {
        $this->get('/v1/installation/thresholds')->assertStatus(401)
            ->assertExactJson(['error' => 'installazione_non_valida']);
    }
}
