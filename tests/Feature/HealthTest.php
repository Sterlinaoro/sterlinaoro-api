<?php

namespace Tests\Feature;

use App\Models\Price;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_returns_ok(): void
    {
        $this->getJson('/v1/health')->assertOk()->assertExactJson(['ok' => true, 'prezzo_aggiornato' => false]);
    }

    public function test_health_reports_stale_price(): void
    {
        $this->getJson('/v1/health')->assertExactJson(['ok' => true, 'prezzo_aggiornato' => false]);

        Price::create(['recorded_at' => now()->subMinutes(5), 'eur_oz' => 3000, 'eur_g' => 96.4]);
        $this->getJson('/v1/health')->assertExactJson(['ok' => true, 'prezzo_aggiornato' => true]);

        Price::query()->delete();
        Price::create(['recorded_at' => now()->subMinutes(16), 'eur_oz' => 3000, 'eur_g' => 96.4]);
        $this->getJson('/v1/health')->assertExactJson(['ok' => true, 'prezzo_aggiornato' => false]);
    }

    public function test_hsts_header_on_https(): void
    {
        $this->getJson('https://localhost/v1/health')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_security_headers_on_api_and_web_page(): void
    {
        foreach ([$this->getJson('/v1/health'), $this->get('/cancella-account')] as $response) {
            $response->assertOk()
                ->assertHeader('X-Frame-Options', 'DENY')
                ->assertHeader('X-Content-Type-Options', 'nosniff')
                ->assertHeader('Referrer-Policy', 'no-referrer');
        }
    }

    public function test_no_hsts_header_on_http(): void
    {
        $this->getJson('http://localhost/v1/health')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }
}
