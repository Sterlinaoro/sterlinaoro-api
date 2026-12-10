<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A8 (R38): aggiornamento obbligatorio dell'app tramite l'intestazione X-App-Version. */
class MinAppVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_older_version_gets_426_even_without_token(): void
    {
        config(['sterlinaoro.min_app_version' => '1.1.0']);

        $this->getJson('/v1/account', ['X-App-Version' => '1.0.9'])
            ->assertStatus(426)
            ->assertExactJson(['error' => 'aggiorna_app']);
        $this->getJson('/v1/health', ['X-App-Version' => '0.9.99'])->assertStatus(426);
    }

    public function test_minimum_and_newer_versions_pass(): void
    {
        config(['sterlinaoro.min_app_version' => '1.1.0']);

        $this->getJson('/v1/health', ['X-App-Version' => '1.1.0'])->assertOk();
        $this->getJson('/v1/health', ['X-App-Version' => '1.2.0'])->assertOk();
        $this->getJson('/v1/health', ['X-App-Version' => '1.10.0'])->assertOk();
    }

    public function test_missing_or_malformed_header_passes(): void
    {
        config(['sterlinaoro.min_app_version' => '1.1.0']);

        $this->getJson('/v1/health')->assertOk();
        $this->getJson('/v1/health', ['X-App-Version' => 'abc'])->assertOk();
        $this->getJson('/v1/health', ['X-App-Version' => '1.0'])->assertOk();
        $this->getJson('/v1/health', ['X-App-Version' => '1.0.0-beta'])->assertOk();
        $this->getJson('/v1/health', ['X-App-Version' => ''])->assertOk();
    }

    public function test_empty_minimum_turns_the_check_off(): void
    {
        config(['sterlinaoro.min_app_version' => '']);
        $this->getJson('/v1/health', ['X-App-Version' => '0.0.1'])->assertOk();

        config(['sterlinaoro.min_app_version' => null]);
        $this->getJson('/v1/health', ['X-App-Version' => '0.0.1'])->assertOk();
    }

    public function test_deletion_page_is_not_touched(): void
    {
        config(['sterlinaoro.min_app_version' => '1.1.0']);

        $this->get('/cancella-account', ['X-App-Version' => '1.0.0'])->assertOk();
    }

    public function test_default_is_off(): void
    {
        $this->assertEmpty(config('sterlinaoro.min_app_version'));
    }
}
